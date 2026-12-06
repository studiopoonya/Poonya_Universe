<?php

namespace Tests\Feature;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** Several photos per studio: upload, reorder, remove; the first is the cover. */
class StudioPhotosTest extends TestCase
{
    private function form(array $extra = []): array
    {
        return $extra + ['name' => 'Studio A', 'description' => 'x', 'price' => '50000', 'capacity' => '4', 'color' => '#7C3AED', 'is_active' => '1'];
    }

    public function test_create_with_several_photos(): void
    {
        Storage::fake('public');

        $res = $this->asUser($this->admin())->post('/api/admin/studios', $this->form([
            'photos' => [UploadedFile::fake()->image('a.jpg'), UploadedFile::fake()->image('b.jpg'), UploadedFile::fake()->image('c.png')],
        ]), ['Accept' => 'application/json'])->assertCreated();

        $photos = $res->json('photos');
        $this->assertCount(3, $photos);
        $this->assertSame($photos[0], $res->json('thumbnail_url')); // the first is the cover
        foreach ($photos as $url) Storage::disk('public')->assertExists(self::diskPath($url));

        // Public studio list carries them for the booking page banner
        $this->getJson('/api/studios')->assertJsonPath('0.photos', $photos);
    }

    public function test_reorder_remove_and_add_on_edit(): void
    {
        Storage::fake('public');
        $admin = $this->admin();
        $id = $this->asUser($admin)->post('/api/admin/studios', $this->form([
            'photos' => [UploadedFile::fake()->image('a.jpg'), UploadedFile::fake()->image('b.jpg')],
        ]), ['Accept' => 'application/json'])->json('id');
        [$a, $b] = \App\Models\Studio::find($id)->photos;

        // Keep b as the new cover, drop a, add one new photo; a URL from elsewhere is ignored
        $res = $this->asUser($admin)->post("/api/admin/studios/{$id}", $this->form([
            '_method' => 'PUT',
            'photo_order' => [$b, 'https://evil.example/x.jpg', 'new:0'],
            'photos' => [UploadedFile::fake()->image('c.jpg')],
        ]), ['Accept' => 'application/json'])->assertOk();

        $photos = $res->json('photos');
        $this->assertCount(2, $photos);
        $this->assertSame($b, $photos[0]);
        $this->assertSame($b, $res->json('thumbnail_url'));
        Storage::disk('public')->assertMissing(self::diskPath($a)); // removed photo's file is deleted
    }

    public function test_edit_without_photo_fields_keeps_them(): void
    {
        Storage::fake('public');
        $admin = $this->admin();
        $id = $this->asUser($admin)->post('/api/admin/studios', $this->form(['photos' => [UploadedFile::fake()->image('a.jpg')]]), ['Accept' => 'application/json'])->json('id');

        $this->asUser($admin)->putJson("/api/admin/studios/{$id}", ['price' => 60000])->assertOk()->assertJsonCount(1, 'photos');
    }

    public function test_at_most_eight_photos(): void
    {
        Storage::fake('public');
        $files = array_map(fn ($i) => UploadedFile::fake()->image("p{$i}.jpg"), range(1, 9));

        $this->asUser($this->admin())->post('/api/admin/studios', $this->form(['photos' => $files]), ['Accept' => 'application/json'])->assertStatus(422);
    }

    public function test_older_studio_with_one_thumbnail_still_shows_it(): void
    {
        $studio = $this->studio(['thumbnail_url' => '/storage/studios/old.jpg']);

        $this->assertSame([url('/storage/studios/old.jpg')], $studio->fresh()->photos);
    }

    public function test_deleting_a_studio_deletes_its_photo_files(): void
    {
        Storage::fake('public');
        $admin = $this->admin();
        $id = $this->asUser($admin)->post('/api/admin/studios', $this->form([
            'photos' => [UploadedFile::fake()->image('a.jpg'), UploadedFile::fake()->image('b.jpg')],
        ]), ['Accept' => 'application/json'])->json('id');
        $photos = \App\Models\Studio::find($id)->photos;

        $this->asUser($admin)->deleteJson("/api/admin/studios/{$id}")->assertOk();

        foreach ($photos as $url) Storage::disk('public')->assertMissing(self::diskPath($url));
    }

    public function test_removing_every_photo(): void
    {
        Storage::fake('public');
        $admin = $this->admin();
        $id = $this->asUser($admin)->post('/api/admin/studios', $this->form(['photos' => [UploadedFile::fake()->image('a.jpg')]]), ['Accept' => 'application/json'])->json('id');

        // The form sends an empty photo_order when the last photo was removed
        $this->asUser($admin)->post("/api/admin/studios/{$id}", $this->form(['_method' => 'PUT', 'photo_order' => '']), ['Accept' => 'application/json'])
            ->assertOk()->assertJsonPath('photos', [])->assertJsonPath('thumbnail_url', null);
    }

    public function test_two_studios_may_share_a_name(): void
    {
        $admin = $this->admin();
        $a = $this->asUser($admin)->postJson('/api/admin/studios', $this->form())->assertCreated()->json();
        $b = $this->asUser($admin)->postJson('/api/admin/studios', $this->form())->assertCreated()->json();
        $this->assertNotSame($a['slug'], $b['slug']);

        // Renaming one to the other's name, and saving with an unchanged name, both work
        $c = $this->asUser($admin)->postJson('/api/admin/studios', $this->form(['name' => 'Studio C']))->json();
        $this->asUser($admin)->putJson("/api/admin/studios/{$c['id']}", ['name' => 'Studio A'])->assertOk();
        $this->asUser($admin)->putJson("/api/admin/studios/{$a['id']}", ['name' => 'Studio A'])->assertOk()->assertJsonPath('slug', $a['slug']);
    }

    public function test_photo_urls_are_full_urls_so_the_site_domain_can_load_them(): void
    {
        $this->studio(['thumbnail_url' => '/storage/studios/old.jpg']);

        $this->getJson('/api/studios')
            ->assertJsonPath('0.photos.0', url('/storage/studios/old.jpg'))
            ->assertJsonPath('0.thumbnail_url', url('/storage/studios/old.jpg'));
        $this->assertSame('/storage/studios/old.jpg', \App\Models\Studio::first()->getRawOriginal('thumbnail_url'), 'stored without the domain');
    }

    private static function diskPath(string $url): string
    {
        return ltrim(substr((string) parse_url($url, PHP_URL_PATH), strlen('/storage/')), '/');
    }
}
