<?php

namespace App\Services;

use App\Contracts\StorageServiceInterface;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class SupabaseStorageService implements StorageServiceInterface
{
    private string $projectUrl;

    private string $serviceRoleKey;

    private string $baseUrl;

    /** @var array<int, string> */
    protected array $allowedImageMimes = ['image/jpeg', 'image/png', 'image/gif', 'image/webp'];

    /** @var array<string, string> MIME type => extension used in the storage key. */
    protected array $imageExtensions = [
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/gif' => 'gif',
        'image/webp' => 'webp',
    ];

    /** @var array<int, string> */
    protected array $allowedDocumentMimes = [
        'application/pdf',
        'application/msword',
        'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        'image/jpeg',
        'image/png',
    ];

    protected int $maxImageSize;

    protected int $maxDocumentSize;

    public function __construct()
    {
        /** @var string $projectUrl */
        $projectUrl = config('supabase-storage.project_url', '');
        $this->projectUrl = rtrim($projectUrl, '/');

        /** @var string $serviceRoleKey */
        $serviceRoleKey = config('supabase-storage.service_role_key', '');
        $this->serviceRoleKey = $serviceRoleKey;

        /** @var string $baseUrl */
        $baseUrl = config('supabase-storage.base_url', '');
        $this->baseUrl = rtrim($baseUrl, '/');

        /** @var int $maxImageSize */
        $maxImageSize = config('supabase-storage.max_image_size', 5120);
        $this->maxImageSize = $maxImageSize;
        /** @var int $maxDocumentSize */
        $maxDocumentSize = config('supabase-storage.max_document_size', 10240);
        $this->maxDocumentSize = $maxDocumentSize;

        // Accepted image MIME types and their storage-key extensions come
        // from config so request validation, this driver and the local driver
        // cannot drift apart (which previously turned an accepted AVIF upload
        // into a 500).
        /** @var array<string, string> $imageTypes */
        $imageTypes = config('supabase-storage.image_types', $this->imageExtensions);
        if ($imageTypes !== []) {
            $this->imageExtensions = $imageTypes;
            $this->allowedImageMimes = array_keys($imageTypes);
        }
    }

    public function uploadImage(UploadedFile $file, string $bucket, ?string $path = null): string
    {
        $this->validateImage($file);

        $key = $this->generateKey($file, $bucket, $path);

        $this->uploadRaw($key, $file);

        return $key;
    }

    public function uploadDocument(UploadedFile $file, string $bucket, ?string $path = null): string
    {
        $this->validateDocument($file);

        $key = $this->generateKey($file, $bucket, $path);

        $this->uploadRaw($key, $file);

        return $key;
    }

    public function deleteFile(string $url, string $bucket): bool
    {
        if (empty($url)) {
            return false;
        }

        try {
            $key = $this->extractKeyFromUrl($url);

            if (! $key) {
                Log::warning('Could not extract storage key from URL', ['url' => $url]);

                return false;
            }

            $urlBucket = $this->extractBucketFromKey($key);
            if ($urlBucket !== $bucket) {
                Log::warning('Rejected storage mutation for mismatched bucket', [
                    'authorized_bucket' => $bucket,
                    'url_bucket' => $urlBucket,
                ]);

                return false;
            }

            $objectPath = $this->extractObjectPathFromKey($key);

            $response = Http::withHeaders($this->authHeaders())
                ->timeout(30)
                ->delete("{$this->storageApiUrl()}/object/{$bucket}/{$objectPath}");

            if ($response->successful()) {
                Log::info('File deleted from Supabase Storage', [
                    'bucket' => $bucket,
                    'key' => $key,
                ]);

                return true;
            }

            if ($response->status() === 404) {
                Log::warning('File not found in Supabase Storage during delete', [
                    'bucket' => $bucket,
                    'key' => $key,
                ]);

                return false;
            }

            Log::warning('Failed to delete file from Supabase Storage', [
                'bucket' => $bucket,
                'key' => $key,
                'status' => $response->status(),
                'body' => $response->body(),
            ]);

            return false;
        } catch (ConnectionException $e) {
            Log::error('Network error deleting file from Supabase Storage', [
                'bucket' => $bucket,
                'error' => $e->getMessage(),
            ]);

            return false;
        } catch (\Exception $e) {
            Log::warning('Failed to delete file from storage', [
                'bucket' => $bucket,
                'error' => $e->getMessage(),
            ]);

            return false;
        }
    }

    public function replaceFile(string $oldUrl, UploadedFile $newFile, string $bucket, ?string $path = null): string
    {
        if (! $this->deleteFile($oldUrl, $bucket)) {
            throw new \InvalidArgumentException('The existing storage object is invalid or outside the authorized bucket.');
        }

        return $this->uploadImage($newFile, $bucket, $path);
    }

    public function generatePublicUrl(string $key, string $bucket): string
    {
        // A private object must never be handed out with a permanent public
        // URL. Callers may use temporaryUrl() explicitly; if they do not, sign
        // here rather than silently exposing the object.
        if ($this->isPrivateBucket($bucket)) {
            return $this->temporaryUrl($key, $bucket) ?? '';
        }

        if ($this->baseUrl) {
            return $this->baseUrl.'/'.$bucket.'/'.$this->stripBucketFromKey($key, $bucket);
        }

        return "{$this->projectUrl}/storage/v1/object/public/{$bucket}/{$this->stripBucketFromKey($key, $bucket)}";
    }

    /**
     * Short-lived signed URL for a private bucket.
     *
     * Supabase signs server-side with the service-role key. The returned
     * `signedURL` is relative to the storage API root, so it is rebased onto
     * the project URL rather than the optional CDN base URL used for public
     * objects.
     */
    public function temporaryUrl(string $key, string $bucket, int $ttlSeconds = 900): ?string
    {
        $normalized = $key;

        if (str_starts_with($key, 'http://') || str_starts_with($key, 'https://')) {
            $extracted = $this->extractKeyFromUrl($key);

            if ($extracted === null || $extracted === '') {
                Log::warning('Could not extract a storage key for signing', ['bucket' => $bucket]);

                return null;
            }

            $normalized = str_starts_with($extracted, $bucket.'/')
                ? $extracted
                : $bucket.'/'.$extracted;
        }

        $objectPath = $this->stripBucketFromKey($normalized, $bucket);

        if ($objectPath === '') {
            return null;
        }

        try {
            $response = Http::withHeaders($this->authHeaders())
                ->acceptJson()
                ->timeout(15)
                ->post("{$this->storageApiUrl()}/object/sign/{$bucket}/{$objectPath}", [
                    'expiresIn' => max(60, $ttlSeconds),
                ]);

            if (! $response->successful()) {
                Log::warning('Failed to sign a Supabase storage URL', [
                    'bucket' => $bucket,
                    'status' => $response->status(),
                ]);

                return null;
            }

            /** @var mixed $signedPath */
            $signedPath = $response->json('signedURL');

            if (! is_string($signedPath) || $signedPath === '') {
                Log::warning('Supabase sign response did not contain signedURL', [
                    'bucket' => $bucket,
                ]);

                return null;
            }

            if (str_starts_with($signedPath, 'http://') || str_starts_with($signedPath, 'https://')) {
                return $signedPath;
            }

            return $this->storageApiUrl().'/'.ltrim($signedPath, '/');
        } catch (\Throwable $e) {
            Log::warning('Failed to sign a Supabase storage URL', [
                'bucket' => $bucket,
                'error' => $e->getMessage(),
            ]);

            return null;
        }
    }

    protected function isPrivateBucket(string $bucket): bool
    {
        /** @var array<string, array<string, mixed>> $buckets */
        $buckets = config('supabase-storage.buckets', []);

        return ($buckets[trim($bucket, '/')]['public'] ?? true) === false;
    }

    public function getBucketUrl(string $bucket): string
    {
        if ($this->baseUrl) {
            return $this->baseUrl.'/'.$bucket;
        }

        return "{$this->projectUrl}/storage/v1/object/public/{$bucket}";
    }

    public function fileExists(string $key, string $bucket): bool
    {
        try {
            $objectPath = $this->stripBucketFromKey($key, $bucket);

            $response = Http::withHeaders($this->authHeaders())
                ->timeout(15)
                ->head("{$this->storageApiUrl()}/object/{$bucket}/{$objectPath}");

            return $response->successful();
        } catch (\Exception $e) {
            Log::warning('Error checking file existence in Supabase Storage', [
                'bucket' => $bucket,
                'key' => $key,
                'error' => $e->getMessage(),
            ]);

            return false;
        }
    }

    /** @return ?array<string, mixed> */
    public function getFileMetadata(string $key, string $bucket): ?array
    {
        try {
            $objectPath = $this->stripBucketFromKey($key, $bucket);

            $response = Http::withHeaders($this->authHeaders())
                ->timeout(15)
                ->get("{$this->storageApiUrl()}/object/{$bucket}/{$objectPath}/info");

            if ($response->successful()) {
                /** @var array<string, mixed> $metadata */
                $metadata = $response->json();

                return $metadata;
            }

            return null;
        } catch (\Exception $e) {
            Log::warning('Error getting file metadata from Supabase Storage', [
                'bucket' => $bucket,
                'key' => $key,
                'error' => $e->getMessage(),
            ]);

            return null;
        }
    }

    public function createBucket(string $name, bool $public = true): bool
    {
        try {
            $checkResponse = Http::withHeaders($this->authHeaders())
                ->timeout(15)
                ->get("{$this->storageApiUrl()}/bucket/{$name}");

            if ($checkResponse->successful()) {
                return true;
            }

            $response = Http::withHeaders($this->authHeaders())
                ->timeout(30)
                ->post("{$this->storageApiUrl()}/bucket", [
                    'name' => $name,
                    'id' => $name,
                    'public' => $public,
                ]);

            if ($response->successful()) {
                Log::info('Supabase storage bucket created', [
                    'bucket' => $name,
                    'public' => $public,
                ]);

                return true;
            }

            Log::error('Failed to create Supabase storage bucket', [
                'bucket' => $name,
                'status' => $response->status(),
                'body' => $response->body(),
            ]);

            return false;
        } catch (\Exception $e) {
            Log::error('Error creating Supabase storage bucket', [
                'bucket' => $name,
                'error' => $e->getMessage(),
            ]);

            return false;
        }
    }

    public function deleteBucket(string $name): bool
    {
        try {
            $response = Http::withHeaders($this->authHeaders())
                ->timeout(30)
                ->delete("{$this->storageApiUrl()}/bucket/{$name}");

            return $response->successful();
        } catch (\Exception $e) {
            Log::error('Error deleting Supabase storage bucket', [
                'bucket' => $name,
                'error' => $e->getMessage(),
            ]);

            return false;
        }
    }

    protected function uploadRaw(string $key, UploadedFile $file): void
    {
        $bucket = $this->extractBucketFromKey($key);
        $objectPath = $this->extractObjectPathFromKey($key);

        /** @var string $mimeType */
        $mimeType = $file->getMimeType();
        /** @var string $realPath */
        $realPath = $file->getRealPath();

        $bodyContent = file_get_contents($realPath) ?: '';
        $response = Http::withHeaders(array_merge(
            $this->authHeaders(),
            ['Content-Type' => $mimeType]
        ))
            ->timeout(60)
            ->withBody(
                $bodyContent,
                $mimeType
            )
            ->post("{$this->storageApiUrl()}/object/{$bucket}/{$objectPath}");

        if (! $response->successful()) {
            $status = $response->status();
            $body = $response->body();

            $message = match (true) {
                $status === 413 => 'File size exceeds Supabase Storage quota or limit.',
                $status === 403 => 'Permission denied. Check SUPABASE_SERVICE_ROLE_KEY.',
                $status === 404 => "Storage bucket '{$bucket}' does not exist. Run php artisan supabase:create-buckets.",
                $status === 507 => 'Supabase Storage quota exceeded on the free plan.',
                $status >= 500 => 'Supabase Storage server error. Try again later.',
                default => "Upload failed with status {$status}: {$body}",
            };

            Log::error('Supabase Storage upload failed', [
                'bucket' => $bucket,
                'key' => $key,
                'status' => $status,
                'body' => $body,
            ]);

            throw new \RuntimeException($message);
        }

        Log::info('File uploaded to Supabase Storage', [
            'bucket' => $bucket,
            'key' => $key,
            'size' => $file->getSize(),
            'mime' => $mimeType,
        ]);
    }

    protected function generateKey(UploadedFile $file, string $bucket, ?string $path = null): string
    {
        $uuid = (string) Str::uuid();
        // Derive the extension from the already-validated content MIME type —
        // the client-supplied filename extension is never trusted (validate*
        // runs before generateKey, so the MIME is guaranteed allowlisted).
        $extension = $this->extensionForMime($file->getMimeType());
        $filename = $extension !== null ? $uuid.'.'.$extension : $uuid;

        if ($path) {
            return trim($bucket, '/').'/'.trim($path, '/').'/'.$filename;
        }

        return trim($bucket, '/').'/'.$filename;
    }

    /**
     * Server-derived extension for a validated MIME type.
     */
    protected function extensionForMime(?string $mime): ?string
    {
        if ($mime !== null && isset($this->imageExtensions[$mime])) {
            return $this->imageExtensions[$mime];
        }

        return match ($mime) {
            'application/pdf' => 'pdf',
            'application/msword' => 'doc',
            'application/vnd.openxmlformats-officedocument.wordprocessingml.document' => 'docx',
            default => null,
        };
    }

    protected function extractKeyFromUrl(string $url): ?string
    {
        $prefixes = [];

        if ($this->baseUrl) {
            $prefixes[] = $this->baseUrl.'/';
        }

        $prefixes[] = $this->projectUrl.'/storage/v1/object/public/';

        foreach ($prefixes as $prefix) {
            if (str_starts_with($url, $prefix)) {
                return substr($url, strlen($prefix));
            }
        }

        $parsed = parse_url($url);
        $path = $parsed['path'] ?? '';

        $knownBuckets = ['profiles/', 'events/', 'documents/', 'ids/', 'attachments/'];
        foreach ($knownBuckets as $bp) {
            $pos = strpos($path, '/'.$bp);
            if ($pos !== false) {
                return substr($path, $pos + 1);
            }
            $pos = strpos($path, $bp);
            if ($pos !== false) {
                return substr($path, $pos);
            }
        }

        $cleanPath = ltrim($path, '/');
        $prefixes = array_merge(
            ['storage/v1/object/public/', 'storage/v1/object/'],
            $knownBuckets
        );
        foreach ($prefixes as $prefix) {
            if (str_starts_with($cleanPath, $prefix)) {
                return substr($cleanPath, strlen($prefix));
            }
        }

        return $cleanPath ?: null;
    }

    protected function extractBucketFromKey(string $key): string
    {
        $parts = explode('/', $key);

        return $parts[0];
    }

    protected function extractObjectPathFromKey(string $key): string
    {
        $parts = explode('/', $key);
        array_shift($parts);

        return implode('/', $parts);
    }

    protected function stripBucketFromKey(string $key, string $bucket): string
    {
        if (str_starts_with($key, $bucket.'/')) {
            return substr($key, strlen($bucket) + 1);
        }

        return $key;
    }

    protected function storageApiUrl(): string
    {
        return "{$this->projectUrl}/storage/v1";
    }

    /** @return array<string, string> */
    protected function authHeaders(): array
    {
        return [
            'Authorization' => "Bearer {$this->serviceRoleKey}",
            'apikey' => $this->serviceRoleKey,
        ];
    }

    protected function validateImage(UploadedFile $file): void
    {
        if (! in_array($file->getMimeType(), $this->allowedImageMimes)) {
            throw new \InvalidArgumentException(
                sprintf(
                    'Invalid image type. Allowed: %s. Got: %s.',
                    implode(', ', $this->allowedImageMimes),
                    $file->getMimeType()
                )
            );
        }

        $maxBytes = $this->maxImageSize * 1024;
        if ($file->getSize() > $maxBytes) {
            throw new \InvalidArgumentException(
                sprintf(
                    'Image size must not exceed %d KB. Got %d KB.',
                    $this->maxImageSize,
                    round($file->getSize() / 1024)
                )
            );
        }

        $dimensions = @getimagesize($file->getRealPath());
        if ($dimensions) {
            [$width, $height] = $dimensions;
            if ($width > 4096 || $height > 4096) {
                throw new \InvalidArgumentException(
                    'Image dimensions must not exceed 4096x4096 pixels.'
                );
            }
        }
    }

    protected function validateDocument(UploadedFile $file): void
    {
        if (! in_array($file->getMimeType(), $this->allowedDocumentMimes)) {
            throw new \InvalidArgumentException(
                sprintf(
                    'Invalid document type. Allowed: %s. Got: %s.',
                    implode(', ', $this->allowedDocumentMimes),
                    $file->getMimeType()
                )
            );
        }

        $maxBytes = $this->maxDocumentSize * 1024;
        if ($file->getSize() > $maxBytes) {
            throw new \InvalidArgumentException(
                sprintf(
                    'Document size must not exceed %d KB. Got %d KB.',
                    $this->maxDocumentSize,
                    round($file->getSize() / 1024)
                )
            );
        }
    }
}
