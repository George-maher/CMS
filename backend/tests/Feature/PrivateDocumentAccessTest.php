<?php

namespace Tests\Feature;

use App\Http\Resources\ChurchApplicationResource;
use App\Models\ChurchApplication;
use App\Services\FileUploadService;
use App\Services\LocalStorageService;
use App\Services\SupabaseStorageService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Tests\TestCase;

/**
 * Regression for audit `I-1`: identity documents in a public bucket.
 *
 * National ID scans and church-permission letters must be reachable only
 * through a short-lived URL that this application generated. Three properties
 * are asserted:
 *
 *   1. private buckets are written to the private disk, never the /storage one;
 *   2. every URL for a private object is signed, time-limited, and scoped to
 *      the bucket — including through the generic `url()` helper, so a caller
 *      that forgets is still safe;
 *   3. the object cannot be fetched without a valid signature, and a signature
 *      for one object cannot be replayed against another.
 */
class PrivateDocumentAccessTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        Storage::fake('public');
    }

    public function test_private_buckets_are_configured_as_private(): void
    {
        $this->assertFalse(config('supabase-storage.buckets.ids.public'));
        $this->assertFalse(config('supabase-storage.buckets.documents.public'));
        $this->assertTrue(config('supabase-storage.buckets.profiles.public'));
        $this->assertTrue(config('supabase-storage.buckets.events.public'));
    }

    public function test_identity_documents_are_written_to_the_private_disk(): void
    {
        $service = new LocalStorageService;
        $file = UploadedFile::fake()->create('national-id.pdf', 20, 'application/pdf');

        $key = $service->uploadDocument($file, 'ids', 'church-applications/42');

        $this->assertStringStartsWith('ids/church-applications/42/', $key);
        $this->assertTrue(
            Storage::disk('local')->exists($key),
            'The document was not written to the private disk.'
        );
        $this->assertFalse(
            Storage::disk('public')->exists($key),
            'The document was written to the publicly served disk.'
        );
    }

    public function test_public_objects_still_use_the_public_disk(): void
    {
        $service = new LocalStorageService;
        $file = UploadedFile::fake()->create('avatar.png', 20, 'image/png');

        $key = $service->uploadImage($file, 'profiles');

        $this->assertTrue(
            Storage::disk('public')->exists($key),
            'A profile image must remain publicly served.'
        );
        $this->assertFalse(Storage::disk('local')->exists($key));
    }

    public function test_temporary_url_is_signed_and_never_a_public_storage_path(): void
    {
        $service = new LocalStorageService;
        $file = UploadedFile::fake()->create('national-id.pdf', 20, 'application/pdf');
        $key = $service->uploadDocument($file, 'ids', 'church-applications/42');

        $url = $service->temporaryUrl($key, 'ids');

        $this->assertNotNull($url);
        $this->assertStringContainsString('/media/ids/', (string) $url);
        $this->assertStringContainsString('signature=', (string) $url);
        $this->assertStringNotContainsString('/storage/', (string) $url);

        // Defence in depth: the generic helper must not hand out a permanent
        // public URL for a private bucket either.
        $public = $service->generatePublicUrl($key, 'ids');

        $this->assertStringNotContainsString('/storage/', $public);
        $this->assertStringContainsString('signature=', $public);
    }

    public function test_signed_url_serves_the_object(): void
    {
        $service = new LocalStorageService;
        $file = UploadedFile::fake()->create('national-id.pdf', 20, 'application/pdf');
        $key = $service->uploadDocument($file, 'ids', 'church-applications/42');

        $url = (string) $service->temporaryUrl($key, 'ids');

        $response = $this->get($this->pathAndQuery($url));

        $response->assertOk();
        $this->assertSame(
            'application/pdf',
            $response->headers->get('Content-Type')
        );
        $this->assertSame('nosniff', $response->headers->get('X-Content-Type-Options'));
    }

    public function test_object_cannot_be_fetched_without_a_signature(): void
    {
        $service = new LocalStorageService;
        $file = UploadedFile::fake()->create('national-id.pdf', 20, 'application/pdf');
        $key = $service->uploadDocument($file, 'ids', 'church-applications/42');

        $response = $this->get('/api/v1/media/ids/'.$key);

        $response->assertStatus(403);
    }

    public function test_signature_for_one_object_cannot_read_another(): void
    {
        $service = new LocalStorageService;

        $first = $service->uploadDocument(
            UploadedFile::fake()->create('first.pdf', 20, 'application/pdf'),
            'ids',
            'church-applications/1'
        );
        $second = $service->uploadDocument(
            UploadedFile::fake()->create('second.pdf', 20, 'application/pdf'),
            'ids',
            'church-applications/2'
        );

        $signedForFirst = (string) $service->temporaryUrl($first, 'ids');

        // Keep the token/expires but point the path at the other object.
        $tampered = str_replace($first, $second, $signedForFirst);

        $this->assertNotSame($signedForFirst, $tampered);
        $this->get($this->pathAndQuery($tampered))->assertStatus(403);
    }

    public function test_public_bucket_cannot_be_served_through_the_media_route(): void
    {
        Storage::disk('public')->put('profiles/avatar.png', 'x');

        $url = URL::temporarySignedRoute(
            'media.show',
            now()->addMinutes(5),
            ['bucket' => 'profiles', 'key' => 'profiles/avatar.png']
        );

        $this->get($this->pathAndQuery($url))->assertNotFound();
    }

    public function test_church_application_resource_emits_a_signed_url(): void
    {
        $service = new LocalStorageService;
        $key = $service->uploadDocument(
            UploadedFile::fake()->create('national-id.pdf', 20, 'application/pdf'),
            'ids',
            'church-applications/7'
        );

        $application = new ChurchApplication;
        $application->front_id_path = $key;
        $application->back_id_path = null;
        $application->church_permission_doc_path = null;

        $payload = (new ChurchApplicationResource($application))->toArray(request());

        $this->assertIsString($payload['front_id_url']);
        $this->assertStringContainsString('signature=', $payload['front_id_url']);
        $this->assertStringNotContainsString('/object/public/', $payload['front_id_url']);
        $this->assertStringNotContainsString('/storage/', $payload['front_id_url']);
        $this->assertNull($payload['back_id_url']);
        $this->assertNull($payload['church_permission_doc_url']);
    }

    public function test_file_upload_service_never_returns_a_public_url_for_ids(): void
    {
        $service = app(FileUploadService::class);
        $file = UploadedFile::fake()->create('national-id.png', 20, 'image/png');

        $key = $service->uploadIdImage($file, '9');
        $url = $service->temporaryUrl($key);

        $this->assertNotNull($url);
        $this->assertStringContainsString('signature=', (string) $url);
        $this->assertStringNotContainsString('/storage/', (string) $url);
    }

    public function test_supabase_driver_signs_private_objects(): void
    {
        config([
            'supabase-storage.project_url' => 'https://project.supabase.co',
            'supabase-storage.service_role_key' => 'service-role-key',
        ]);

        Http::fake([
            'https://project.supabase.co/storage/v1/object/sign/*' => Http::response([
                'signedURL' => '/object/sign/ids/church-applications/5/id.pdf?token=abc',
            ]),
        ]);

        $service = new SupabaseStorageService;

        $signed = $service->temporaryUrl('ids/church-applications/5/id.pdf', 'ids', 600);

        $this->assertSame(
            'https://project.supabase.co/storage/v1/object/sign/ids/church-applications/5/id.pdf?token=abc',
            $signed
        );

        // The generic helper must never fall back to the permanent public URL
        // for a private bucket.
        $viaPublic = $service->generatePublicUrl('ids/church-applications/5/id.pdf', 'ids');

        $this->assertStringNotContainsString('/object/public/', $viaPublic);
        $this->assertStringContainsString('token=abc', $viaPublic);

        Http::assertSent(function ($request): bool {
            return str_ends_with($request->url(), '/object/sign/ids/church-applications/5/id.pdf')
                && (int) $request['expiresIn'] === 600;
        });
    }

    public function test_supabase_public_buckets_keep_their_public_url(): void
    {
        config([
            'supabase-storage.project_url' => 'https://project.supabase.co',
            'supabase-storage.service_role_key' => 'service-role-key',
        ]);

        Http::fake();

        $service = new SupabaseStorageService;

        $this->assertSame(
            'https://project.supabase.co/storage/v1/object/public/profiles/abc.jpg',
            $service->generatePublicUrl('profiles/abc.jpg', 'profiles')
        );

        Http::assertNothingSent();
    }

    private function pathAndQuery(string $url): string
    {
        $path = parse_url($url, PHP_URL_PATH);
        $query = parse_url($url, PHP_URL_QUERY);

        return is_string($path)
            ? $path.(is_string($query) ? '?'.$query : '')
            : $url;
    }
}
