<?php

namespace Tests\Feature;

use App\Enums\EventType;
use App\Enums\UserRole;
use App\Models\Church;
use App\Models\Classe;
use App\Models\Event;
use App\Models\Permission;
use App\Models\Stage;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Event ("Activity") image lifecycle: create, list, detail, replace and
 * remove.
 *
 * The regression this locks down is that an upload could succeed while the
 * serialised `image` URL was unusable — because the URL base came from a
 * placeholder `APP_URL` and because the stored key was not the one the
 * public route serves. Every assertion therefore checks the *path that the
 * browser will request*, not just that a string came back.
 */
class EventImageLifecycleTest extends TestCase
{
    use RefreshDatabase;

    private string $publicRoot = '';

    private string $mediaBase = 'http://media.test/storage';

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(PermissionSeeder::class);
        Permission::clearCache();

        // Redirect the public disk to a disposable directory so the suite
        // never writes into (or asserts against) real uploaded files.
        $this->publicRoot = storage_path('framework/testing/disks/event-images');
        File::deleteDirectory($this->publicRoot);

        config([
            'filesystems.default' => 'local',
            'filesystems.disks.public.root' => $this->publicRoot,
            'filesystems.disks.public.url' => $this->mediaBase,
        ]);
        Storage::forgetDisk('public');
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->publicRoot);
        Storage::forgetDisk('public');

        parent::tearDown();
    }

    private function stageFor(Church $church): Stage
    {
        return Stage::query()->where('church_id', $church->id)->first()
            ?? Stage::factory()->create(['church_id' => $church->id]);
    }

    private function classeFor(Church $church): Classe
    {
        return Classe::query()->where('church_id', $church->id)->first()
            ?? Classe::factory()->create([
                'church_id' => $church->id,
                'stage_id' => $this->stageFor($church)->id,
            ]);
    }

    private function stageAdmin(Church $church): User
    {
        return User::factory()->create([
            'role' => UserRole::StageAdmin,
            'church_id' => $church->id,
            'stage_id' => $this->stageFor($church)->id,
            'class_id' => $this->classeFor($church)->id,
        ]);
    }

    private function actAs(User $user): self
    {
        $this->actingAs($user, 'sanctum');

        return $this->withHeader(
            'Authorization',
            'Bearer '.$user->createToken('test', [$user->role->value])->plainTextToken,
        );
    }

    /**
     * A real PNG whose bytes are sniffed as image/png. GD is not required.
     */
    private function makePng(string $name = 'activity.png'): UploadedFile
    {
        $png = base64_decode(
            'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=',
            true
        );
        $path = tempnam(sys_get_temp_dir(), 'test_event_png_');
        file_put_contents($path, $png);

        return new UploadedFile($path, $name, 'image/png', null, true);
    }

    private function makeAvif(string $name = 'activity.avif'): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'test_event_avif_');
        // ftyp box header for AVIF: enough for the MIME sniffer to report
        // image/avif, which is exactly the format that used to pass request
        // validation and then blow up inside the storage driver.
        file_put_contents($path, "\x00\x00\x00\x20ftypavif\x00\x00\x00\x00avifmif1miaf");

        return new UploadedFile($path, $name, 'image/avif', null, true);
    }

    /** @return array<string, mixed> */
    private function eventPayload(string $name, array $overrides = []): array
    {
        return array_merge([
            'name' => $name,
            'type' => EventType::Service->value,
            'is_active' => true,
            'event_date' => now()->addDays(3)->toDateString(),
            'location' => 'Main Hall',
        ], $overrides);
    }

    public function test_created_event_image_is_stored_under_a_key_the_public_url_serves(): void
    {
        $church = Church::factory()->create();
        $admin = $this->stageAdmin($church);

        $response = $this->actAs($admin)
            ->post('/api/v1/events', $this->eventPayload('Photo Activity', [
                'image' => $this->makePng(),
            ]));

        $response->assertStatus(201);

        $event = Event::query()->where('name', 'Photo Activity')->firstOrFail();
        $key = (string) $event->image;

        // Keys are `<bucket>/<uuid>.<ext>`; the request path must not be
        // duplicated into the object key.
        $this->assertMatchesRegularExpression('#^events/[0-9a-f-]{36}\.png$#', $key);

        $url = (string) $response->json('data.image');
        $this->assertSame($this->mediaBase.'/'.$key, $url);

        // The URL the browser receives maps to a file that actually exists.
        $urlPath = (string) parse_url($url, PHP_URL_PATH);
        $this->assertSame('/storage/'.$key, $urlPath);
        $this->assertSame(
            str_replace('\\', '/', $this->publicRoot.'/'.$key),
            str_replace('\\', '/', Storage::disk('public')->path($key)),
        );
        $this->assertFileExists($this->publicRoot.'/'.$key);
    }

    public function test_event_image_is_exposed_in_the_list_and_the_detail_view(): void
    {
        $church = Church::factory()->create();
        $admin = $this->stageAdmin($church);

        $created = $this->actAs($admin)
            ->post('/api/v1/events', $this->eventPayload('Listed Activity', [
                'image' => $this->makePng(),
            ]))
            ->assertStatus(201);

        $eventId = (int) $created->json('data.id');
        $expectedUrl = (string) $created->json('data.image');

        $list = $this->actAs($admin)->getJson('/api/v1/events')->assertStatus(200);
        $listed = collect($list->json('data'))->firstWhere('id', $eventId);
        $this->assertIsArray($listed);
        $this->assertSame($expectedUrl, $listed['image'] ?? null);

        $detail = $this->actAs($admin)
            ->getJson('/api/v1/events/'.$eventId)
            ->assertStatus(200);
        $this->assertSame($expectedUrl, $detail->json('data.image'));
    }

    public function test_replacing_the_image_stores_the_new_file_and_deletes_the_old_one(): void
    {
        $church = Church::factory()->create();
        $admin = $this->stageAdmin($church);

        $created = $this->actAs($admin)
            ->post('/api/v1/events', $this->eventPayload('Replaceable Activity', [
                'image' => $this->makePng('first.png'),
            ]))
            ->assertStatus(201);

        $eventId = (int) $created->json('data.id');
        $oldKey = (string) Event::query()->findOrFail($eventId)->image;
        $this->assertTrue(Storage::disk('public')->exists($oldKey));

        // The UI uploads a replacement with POST + `_method=PUT` because a
        // real multipart PUT is not supported by every proxy.
        $replaced = $this->actAs($admin)
            ->post('/api/v1/events/'.$eventId, $this->eventPayload('Replaceable Activity', [
                '_method' => 'PUT',
                'image' => $this->makePng('second.png'),
            ]))
            ->assertStatus(200);

        $newKey = (string) Event::query()->findOrFail($eventId)->image;

        $this->assertNotSame($oldKey, $newKey);
        $this->assertFalse(Storage::disk('public')->exists($oldKey), 'The previous file must be removed.');
        $this->assertTrue(Storage::disk('public')->exists($newKey));
        $this->assertSame($this->mediaBase.'/'.$newKey, $replaced->json('data.image'));
    }

    public function test_updating_without_a_new_file_keeps_the_existing_image(): void
    {
        $church = Church::factory()->create();
        $admin = $this->stageAdmin($church);

        $created = $this->actAs($admin)
            ->post('/api/v1/events', $this->eventPayload('Stable Activity', [
                'image' => $this->makePng(),
            ]))
            ->assertStatus(201);

        $eventId = (int) $created->json('data.id');
        $key = (string) Event::query()->findOrFail($eventId)->image;

        $this->actAs($admin)
            ->putJson('/api/v1/events/'.$eventId, $this->eventPayload('Stable Activity', [
                'location' => 'Upper Hall',
            ]))
            ->assertStatus(200)
            ->assertJsonPath('data.image', $this->mediaBase.'/'.$key);

        $this->assertSame($key, (string) Event::query()->findOrFail($eventId)->image);
        $this->assertTrue(Storage::disk('public')->exists($key));
    }

    public function test_removing_the_image_clears_the_column_and_deletes_the_file(): void
    {
        $church = Church::factory()->create();
        $admin = $this->stageAdmin($church);

        $created = $this->actAs($admin)
            ->post('/api/v1/events', $this->eventPayload('Clearable Activity', [
                'image' => $this->makePng(),
            ]))
            ->assertStatus(201);

        $eventId = (int) $created->json('data.id');
        $key = (string) Event::query()->findOrFail($eventId)->image;

        $this->actAs($admin)
            ->putJson('/api/v1/events/'.$eventId, [
                'remove_image' => true,
            ])
            ->assertStatus(200)
            ->assertJsonPath('data.image', null);

        $this->assertNull(Event::query()->findOrFail($eventId)->image);
        $this->assertFalse(Storage::disk('public')->exists($key));
    }

    public function test_an_image_stored_under_the_legacy_nested_key_still_renders_and_deletes(): void
    {
        // Files uploaded before the key layout was corrected live at
        // events/uploads/events/<uuid>.png. They must keep working: no
        // destructive migration, no broken history.
        $church = Church::factory()->create();
        $admin = $this->stageAdmin($church);

        $legacyKey = 'events/uploads/events/'.Str::uuid().'.png';
        Storage::disk('public')->put($legacyKey, 'legacy-bytes');

        $event = Event::factory()->create([
            'church_id' => $church->id,
            'stage_id' => $this->stageFor($church)->id,
            'image' => $legacyKey,
        ]);

        $this->actAs($admin)
            ->getJson('/api/v1/events/'.$event->id)
            ->assertStatus(200)
            ->assertJsonPath('data.image', $this->mediaBase.'/'.$legacyKey);

        $this->actAs($admin)
            ->putJson('/api/v1/events/'.$event->id, ['remove_image' => true])
            ->assertStatus(200);

        $this->assertFalse(Storage::disk('public')->exists($legacyKey));
    }

    public function test_an_unsupported_image_type_is_rejected_as_a_validation_error_not_a_server_error(): void
    {
        $church = Church::factory()->create();
        $admin = $this->stageAdmin($church);

        $response = $this->actAs($admin)
            ->post('/api/v1/events', $this->eventPayload('AVIF Activity', [
                'image' => $this->makeAvif(),
            ]));

        // Request validation and the storage drivers share one allow-list, so
        // an unaccepted format can never reach the driver and 500.
        $response->assertStatus(422)->assertJsonValidationErrors('image');
        $this->assertDatabaseMissing('events', ['name' => 'AVIF Activity']);
    }

    public function test_the_rejection_message_is_translated_in_arabic(): void
    {
        app()->setLocale('ar');

        $church = Church::factory()->create();
        $admin = $this->stageAdmin($church);

        $response = $this->actAs($admin)
            ->post('/api/v1/events', $this->eventPayload('Arabic AVIF Activity', [
                'image' => $this->makeAvif(),
            ]));

        $response->assertStatus(422)->assertJsonValidationErrors('image');

        $message = (string) $response->json('errors.image.0');
        $label = (string) __('validation.attributes.image');

        $this->assertStringContainsString($label, $message);
    }
}
