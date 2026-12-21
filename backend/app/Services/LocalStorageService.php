<?php

namespace App\Services;

use App\Contracts\StorageServiceInterface;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;

class LocalStorageService implements StorageServiceInterface
{
    protected string $disk;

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
        /** @var string $diskDefault */
        $diskDefault = config('filesystems.default');
        /** @var int $maxImageSize */
        $maxImageSize = config('supabase-storage.max_image_size', 5120);
        $this->maxImageSize = $maxImageSize;
        /** @var int $maxDocumentSize */
        $maxDocumentSize = config('supabase-storage.max_document_size', 10240);
        $this->maxDocumentSize = $maxDocumentSize;

        // The accepted image MIME types and the extension used for each key
        // come from config so validation, this driver and the Supabase driver
        // can never disagree about what an upload accepts.
        /** @var array<string, string> $imageTypes */
        $imageTypes = config('supabase-storage.image_types', $this->imageExtensions);
        if ($imageTypes !== []) {
            $this->imageExtensions = $imageTypes;
            $this->allowedImageMimes = array_keys($imageTypes);
        }

        $this->disk = $diskDefault === 'local' ? 'public' : $diskDefault;
    }

    public function uploadImage(UploadedFile $file, string $bucket, ?string $path = null): string
    {
        $this->validateImage($file);
        $key = $this->generateKey($file, $bucket, $path);
        Storage::disk($this->diskFor($bucket))->putFileAs(
            dirname($key),
            $file,
            basename($key),
        );
        Log::info('Image uploaded to local storage', [
            'bucket' => $bucket,
            'key' => $key,
            'size' => $file->getSize(),
            'mime' => $file->getMimeType(),
        ]);

        return $key;
    }

    public function uploadDocument(UploadedFile $file, string $bucket, ?string $path = null): string
    {
        $this->validateDocument($file);
        $key = $this->generateKey($file, $bucket, $path);
        Storage::disk($this->diskFor($bucket))->putFileAs(
            dirname($key),
            $file,
            basename($key),
        );
        Log::info('Document uploaded to local storage', [
            'bucket' => $bucket,
            'key' => $key,
            'size' => $file->getSize(),
            'mime' => $file->getMimeType(),
        ]);

        return $key;
    }

    public function deleteFile(string $url, ?string $bucket = null): bool
    {
        if (empty($url)) {
            return false;
        }
        $key = $this->extractKeyFromUrl($url);
        if (! $key) {
            Log::warning('Could not extract storage key from URL', ['url' => $url]);

            return false;
        }

        // Bucket containment (parity with SupabaseStorageService): the key
        // must live under the authorized bucket so a caller claiming bucket A
        // can never mutate objects under bucket B.
        if ($bucket !== null && ! str_starts_with($key, trim($bucket, '/').'/')) {
            Log::warning('Rejected storage mutation for mismatched bucket', [
                'authorized_bucket' => $bucket,
                'key' => $key,
            ]);

            return false;
        }
        try {
            $disk = $this->diskForKey($key, $bucket);

            if (Storage::disk($disk)->exists($key)) {
                Storage::disk($disk)->delete($key);
                Log::info('File deleted from local storage', ['key' => $key]);

                return true;
            }
            Log::warning('File not found in local storage during delete', ['key' => $key]);

            return false;
        } catch (\Exception $e) {
            Log::warning('Failed to delete file from local storage', [
                'key' => $key,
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
        $key = ltrim($key, '/');

        // A private object must never be handed out with a permanent URL. The
        // caller may use temporaryUrl() explicitly, but if it does not, sign
        // here rather than silently exposing the object.
        if ($this->isPrivateBucket($bucket)) {
            return $this->temporaryUrl($key, $bucket) ?? '';
        }

        try {
            $url = Storage::disk($this->disk)->url($key);
        } catch (\RuntimeException $e) {
            // A disk whose `url` is not configured (a testing disk, for
            // example) must never break the endpoint that serialises the
            // resource. A root-relative path is still a valid <img src> and
            // resolves against whatever origin served the API response.
            Log::warning('Public disk has no configured URL; returning a relative media path', [
                'key' => $key,
                'error' => $e->getMessage(),
            ]);

            return '/storage/'.$key;
        }

        return $url !== '' ? $url : '/storage/'.$key;
    }

    /**
     * Short-lived URL for a private object.
     *
     * The local disk has no signed-URL primitive, so this points at the
     * signature-protected media route. The signature covers the expiry and the
     * exact bucket/key pair, and the route only serves the private buckets.
     */
    public function temporaryUrl(string $key, string $bucket, int $ttlSeconds = 900): ?string
    {
        $key = $this->normalizeKey($key, $bucket);

        if ($key === null || $key === '') {
            return null;
        }

        if (! str_starts_with($key, trim($bucket, '/').'/')) {
            Log::warning('Refused to sign an object outside its bucket', [
                'bucket' => $bucket,
                'key' => $key,
            ]);

            return null;
        }

        if (! Route::has('media.show')) {
            Log::warning('Media route is not registered; cannot sign a local private object');

            return null;
        }

        return URL::temporarySignedRoute(
            'media.show',
            now()->addSeconds(max(60, $ttlSeconds)),
            ['bucket' => $bucket, 'key' => $key],
        );
    }

    public function getBucketUrl(string $bucket): string
    {
        /** @var string $appUrl */
        $appUrl = config('app.url', 'http://localhost');
        $baseUrl = rtrim($appUrl, '/');

        return "{$baseUrl}/storage/{$bucket}";
    }

    public function fileExists(string $key, string $bucket): bool
    {
        return Storage::disk($this->diskFor($bucket))->exists($key);
    }

    /** @return ?array<string, mixed> */
    public function getFileMetadata(string $key, string $bucket): ?array
    {
        try {
            $path = Storage::disk($this->diskFor($bucket))->path($key);
            if (! file_exists($path)) {
                return null;
            }

            return [
                'name' => basename($key),
                'size' => filesize($path),
                'mime' => mime_content_type($path) ?: 'application/octet-stream',
                'last_modified' => filemtime($path),
            ];
        } catch (\Exception $e) {
            Log::warning('Error getting file metadata', [
                'key' => $key,
                'error' => $e->getMessage(),
            ]);

            return null;
        }
    }

    /**
     * Buckets that must not be served from the public disk.
     *
     * Read from the same config the Supabase driver uses, so the two drivers
     * can never disagree about which objects are private.
     *
     * @return array<int, string>
     */
    protected function privateBuckets(): array
    {
        /** @var array<string, array<string, mixed>> $buckets */
        $buckets = config('supabase-storage.buckets', []);

        $private = [];
        foreach ($buckets as $name => $definition) {
            if (($definition['public'] ?? true) === false) {
                $private[] = (string) $name;
            }
        }

        return $private;
    }

    protected function isPrivateBucket(string $bucket): bool
    {
        return in_array(trim($bucket, '/'), $this->privateBuckets(), true);
    }

    /**
     * Public objects stay on the configured public disk; private objects go to
     * storage/app/private, which nginx and Laravel's /storage route do not
     * expose.
     */
    protected function diskFor(string $bucket): string
    {
        return $this->isPrivateBucket($bucket) ? 'local' : $this->disk;
    }

    protected function diskForKey(string $key, ?string $bucket = null): string
    {
        $resolved = $bucket !== null ? trim($bucket, '/') : (explode('/', ltrim($key, '/'))[0] ?? '');

        return $this->diskFor($resolved);
    }

    /**
     * Accept either a storage key or a URL and return a bucket-prefixed key.
     */
    protected function normalizeKey(string $key, string $bucket): ?string
    {
        if (str_starts_with($key, 'http://') || str_starts_with($key, 'https://')) {
            $key = (string) $this->extractKeyFromUrl($key);
        }

        $key = ltrim($key, '/');

        return $key !== '' ? $key : null;
    }

    protected function generateKey(UploadedFile $file, string $bucket, ?string $path = null): string
    {
        $uuid = strval(Str::uuid());
        // Derive the extension from the already-validated content MIME type —
        // the client-supplied filename extension is never trusted (validate*
        // runs before generateKey, so the MIME is guaranteed allowlisted).
        $extension = $this->extensionForMime($file->getMimeType());
        $filename = $extension !== null ? $uuid.'.'.$extension : $uuid;
        $parts = [$bucket];
        if ($path) {
            $parts[] = trim($path, '/');
        }
        $parts[] = $filename;

        return implode('/', $parts);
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
        $storagePrefix = '/storage/';
        $pos = strpos($url, $storagePrefix);
        if ($pos !== false) {
            return substr($url, $pos + strlen($storagePrefix));
        }
        $parsed = parse_url($url);
        $path = $parsed['path'] ?? '';
        $clean = ltrim($path, '/');
        if (str_starts_with($clean, 'storage/')) {
            return substr($clean, strlen('storage/'));
        }

        // Signature-protected media route: /api/v1/media/{bucket}/{key}
        if (preg_match('#(?:^|/)media/([a-z0-9_-]+)/(.+)$#i', $clean, $matches) === 1) {
            return $matches[1].'/'.$matches[2];
        }

        return $clean ?: null;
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
