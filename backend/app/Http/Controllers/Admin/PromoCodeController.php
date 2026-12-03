<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\PromoCode;
use Illuminate\Http\{JsonResponse, Request};
use Illuminate\Validation\Rule;

class PromoCodeController extends Controller
{
    public function index(): JsonResponse
    {
        // Personal referral / reward codes are managed by the referral program, not listed here
        $promos = PromoCode::where('kind', 'promo')->latest()->get()->map(fn (PromoCode $p) => [
            ...$p->toArray(),
            'used_count' => $p->usedCount(),
            'label'      => $p->label(),
        ]);

        return response()->json($promos);
    }

    public function store(Request $request): JsonResponse
    {
        $promo = PromoCode::create($this->validated($request));
        \App\Services\Activity::log('promo.created', "Kode promo {$promo->code} dibuat ({$promo->label()})", $promo);

        return response()->json($promo, 201);
    }

    public function update(Request $request, PromoCode $promoCode): JsonResponse
    {
        $promoCode->update($this->validated($request, $promoCode));
        \App\Services\Activity::log('promo.updated', "Kode promo {$promoCode->code} diubah", $promoCode, array_diff_key($promoCode->getChanges(), ['updated_at' => 1]));

        return response()->json($promoCode->fresh());
    }

    public function destroy(PromoCode $promoCode): JsonResponse
    {
        // Bookings keep their discount amount; the link to the code is nulled by the FK
        $promoCode->delete();
        \App\Services\Activity::log('promo.deleted', "Kode promo {$promoCode->code} dihapus");

        return response()->json(['message' => 'Kode promo dihapus.']);
    }

    private function validated(Request $request, ?PromoCode $existing = null): array
    {
        $request->merge(['code' => strtoupper(trim((string) $request->input('code')))]);

        return $request->validate([
            'code'      => ['required', 'string', 'max:32', 'regex:/^[A-Z0-9_-]+$/', Rule::unique('promo_codes', 'code')->ignore($existing?->id)],
            'type'      => ['required', 'in:percent,fixed'],
            'value'     => ['required', 'integer', 'min:1', $request->input('type') === 'percent' ? 'max:100' : 'max:100000000'],
            'max_uses'  => ['nullable', 'integer', 'min:1'],
            'starts_at' => ['nullable', 'date'],
            'ends_at'   => ['nullable', 'date', 'after_or_equal:starts_at'],
            'is_active' => ['boolean'],
            'studio_type' => ['nullable', 'in:' . implode(',', \App\Models\Studio::TYPES)], // null = every studio
        ], [
            'code.regex' => 'Kode promo hanya boleh huruf, angka, - dan _.',
        ]);
    }
}
