<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Studio;
use Illuminate\Http\{JsonResponse, Request};
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class StudioController extends Controller
{
    public function index(): JsonResponse
    {
        return response()->json(Studio::orderBy('sort_order')->get()->each->append('extra_people'));
    }

    public function store(Request $request): JsonResponse
    {
        $data = $this->validated($request);
        $data['slug'] = $this->uniqueSlug($data['name']);

        $data = [...$data, ...$this->photos($request, [])];

        $studio = Studio::create($data);
        \App\Services\Activity::log('studio.created', "Studio \"{$studio->name}\" ditambahkan", $studio);

        return response()->json($studio, 201);
    }

    public function update(Request $request, Studio $studio): JsonResponse
    {
        $data = $this->validated($request, partial: true);
        if (isset($data['name'])) $data['slug'] = $this->uniqueSlug($data['name'], $studio->id);

        // Switching studio ⇄ photobox changes how the day is cut into slots (30 min ⇄ 1 hour)
        $typeChanged = isset($data['type']) && $data['type'] !== $studio->type;
        if ($typeChanged) {
            $active = $studio->bookings()->whereIn('status', ['pending', 'onsite', 'confirmed'])
                ->whereHas('slot', fn ($q) => $q->where('date', '>=', today()->toDateString()))->exists();
            abort_if($active, 422, 'Tipe tidak bisa diubah selama studio ini masih punya booking aktif yang akan datang.');
        }

        $before = $studio->storedPhotos();
        $data   = [...$data, ...$this->photos($request, $before)];

        $studio->update($data);

        // Photos taken off the studio: delete their files
        if (array_key_exists('gallery', $data)) $this->deletePhotos(array_diff($before, $data['gallery']));

        if ($typeChanged) {
            // Rebuild upcoming days with the new slot length (never-booked free slots only)
            $studio->slots()->where('date', '>=', today()->toDateString())->whereIn('status', ['available', 'blocked'])->whereDoesntHave('bookings')->delete();
        } elseif ($studio->isPhotobox() && ($studio->wasChanged('session_quota') || $studio->wasChanged('weekend_session_quota'))) {
            // A new quota can fill or free upcoming hours
            \App\Services\SlotBooker::syncQuota($studio->slots()->where('date', '>=', today()->toDateString())->pluck('id')->all());
        }
        \App\Services\Activity::log('studio.updated', "Studio \"{$studio->name}\" diubah", $studio, array_diff_key($studio->getChanges(), ['updated_at' => 1]));

        return response()->json($studio->fresh());
    }

    public function destroy(Studio $studio): JsonResponse
    {
        abort_if($studio->bookings()->exists(), 422, 'Tidak dapat menghapus studio yang memiliki booking.');

        $this->deletePhotos($studio->photos);

        $studio->delete();
        \App\Services\Activity::log('studio.deleted', "Studio \"{$studio->name}\" dihapus");

        return response()->json(['message' => 'Studio dihapus.']);
    }

    /**
     * The studio's photos after this request, as ['gallery' => [...], 'thumbnail_url' => cover] — or [] to leave them.
     *
     * The form sends `photo_order[]`: each item is a photo the studio already has (its URL) or `new:N`
     * for the N-th uploaded file in `photos[]`. Missing photos are removed; the first one is the cover.
     * (An old-style single `thumbnail` upload replaces the cover.)
     *
     * @param  list<string>  $current
     */
    private function photos(Request $request, array $current): array
    {
        $uploads = $request->file('photos', []);

        if ($request->has('photo_order') || $uploads) {
            $order = $request->input('photo_order') ?: array_map(fn ($i) => "new:{$i}", array_keys($uploads));
            $urls  = [];
            foreach ((array) $order as $item) {
                if (preg_match('/^new:(\d+)$/', (string) $item, $m)) {
                    if (isset($uploads[(int) $m[1]])) $urls[] = Storage::url($uploads[(int) $m[1]]->store('studios', 'public'));
                } elseif (in_array($item = Studio::storedUrl((string) $item), $current, true)) {
                    $urls[] = $item; // only photos this studio already has — never a URL from elsewhere
                }
            }
        } elseif ($request->hasFile('thumbnail')) {
            $urls = [Storage::url($request->file('thumbnail')->store('studios', 'public')), ...array_slice($current, 1)];
        } else {
            return [];
        }

        $urls = array_slice(array_values(array_unique($urls)), 0, Studio::MAX_PHOTOS);

        return ['gallery' => $urls, 'thumbnail_url' => $urls[0] ?? null];
    }

    /** Slug from the name, made unique (slugs are a unique column: two studios may share a name). */
    private function uniqueSlug(string $name, ?int $ignoreId = null): string
    {
        $base = Str::slug($name) ?: 'studio';
        $slug = $base;
        for ($n = 2; Studio::where('slug', $slug)->when($ignoreId, fn ($q) => $q->whereKeyNot($ignoreId))->exists(); $n++) {
            $slug = "{$base}-{$n}";
        }

        return $slug;
    }

    /** Photos live on the 'public' disk; the URL is /storage/<path>. */
    private function deletePhotos(array $urls): void
    {
        foreach ($urls as $url) {
            $path = ltrim(str_replace('/storage/', '', parse_url((string) $url, PHP_URL_PATH) ?? ''), '/');
            if ($path && str_starts_with($path, 'studios/')) Storage::disk('public')->delete($path);
        }
    }

    private function validated(Request $request, bool $partial = false): array
    {
        // An edit may leave fields out ('sometimes'); each rule must be its own array item ("sometimes|required" in one item is not a rule)
        $required = $partial ? ['sometimes', 'required'] : ['required'];
        $data = $request->validate([
            'name'        => [...$required, 'string', 'max:100'],
            'type'        => ['sometimes', 'in:' . implode(',', Studio::TYPES)],
            'session_quota' => ['nullable', 'required_if:type,photobox', 'integer', 'min:1', 'max:100'],
            'weekend_session_quota' => ['nullable', 'integer', 'min:1', 'max:100'],
            'description' => ['nullable', 'string'],
            'price'       => [...$required, 'integer', 'min:0'],
            'weekend_price' => ['nullable', 'integer', 'min:0'],
            'capacity'    => ['integer', 'min:1'],
            'features'    => ['nullable', 'array'],
            'thumbnail'   => ['nullable', 'image', 'mimes:jpeg,png,webp', 'max:5120'],
            'photos'      => ['nullable', 'array', 'max:' . Studio::MAX_PHOTOS],
            'photos.*'    => ['image', 'mimes:jpeg,png,webp', 'max:5120'],
            'photo_order' => ['nullable', 'array', 'max:' . Studio::MAX_PHOTOS],
            'photo_order.*' => ['string', 'max:500'],
            'color'       => ['nullable', 'string', 'max:20'],
            'is_active'   => ['boolean'],
            'sort_order'  => ['integer'],
        ]);

        // The form sends an empty `features` value when every feature was removed
        if (array_key_exists('features', $data)) $data['features'] ??= [];

        if (($data['type'] ?? null) === 'studio') $data['session_quota'] = $data['weekend_session_quota'] = null;

        // Uploads are handled by photos(), not stored as columns
        return array_diff_key($data, array_flip(['thumbnail', 'photos', 'photo_order']));
    }
}
