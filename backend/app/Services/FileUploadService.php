<?php

namespace App\Services;

use App\Contracts\FileUploadServiceInterface;
use App\Contracts\StorageServiceInterface;
use Illuminate\Http\UploadedFile;

class FileUploadService implements FileUploadServiceInterface
{
    /** @var array<string, string> */
    protected array $bucketMap = [
        'uploads/events' => 'events',
        'uploads/profiles' => 'profiles',
        'uploads/avatars' => 'profiles',
        'uploads/documents' => 'documents',
        'uploads/ids' => 'ids',
        'church-applications' => 'ids',
    ];

    public function __construct(
        private readonly StorageServiceInterface $storageService,
    ) {}

    public function upload(UploadedFile $file, string $path): string
    {
        $bucket = $this->resolveBucket($path);

        $mimeType = $file->getMimeType();
        if (is_string($mimeType) && str_starts_with($mimeType, 'image/')) {
            return $this->storageService->uploadImage($file, $bucket, $path);
        }

        return $this->storageService->uploadDocument($file, $bucket, $path);
    }

    public function delete(?string $path): bool
    {
        $value = $path ?? '';

        return $this->storageService->deleteFile($value, $this->resolveBucket($value));
    }

    public function url(string $path): ?string
    {
        if ($path === '') {
            return null;
        }

        if (str_starts_with($path, 'http://') || str_starts_with($path, 'https://')) {
            return $path;
        }

        $bucket = $this->resolveBucket($path);

        return $this->storageService->generatePublicUrl($path, $bucket);
    }

    /**
     * Short-lived URL for a private object such as a national ID scan.
     *
     * Never falls back to `url()`: for a private bucket that would emit a
     * permanent public link, which is exactly the defect this method exists to
     * remove. A null result means "not currently available".
     */
    public function temporaryUrl(string $path): ?string
    {
        if ($path === '') {
            return null;
        }

        $bucket = $this->resolveBucket($path);
        /** @var int $ttl */
        $ttl = config('supabase-storage.signed_url_ttl', 900);

        return $this->storageService->temporaryUrl($path, $bucket, $ttl);
    }

    public function publicDisk(): string
    {
        /** @var string $default */
        $default = config('filesystems.default');

        return $default;
    }

    public function uploadsDisk(): string
    {
        /** @var string $default */
        $default = config('filesystems.default');

        return $default;
    }

    public function uploadProfileImage(UploadedFile $file): string
    {
        return $this->storageService->uploadImage($file, 'profiles');
    }

    public function uploadEventImage(UploadedFile $file): string
    {
        return $this->storageService->uploadImage($file, 'events');
    }

    public function uploadIdImage(UploadedFile $file, string $applicationId): string
    {
        return $this->storageService->uploadImage($file, 'ids', "church-applications/{$applicationId}");
    }

    public function uploadDocumentFile(UploadedFile $file, string $applicationId): string
    {
        return $this->storageService->uploadDocument($file, 'documents', "church-applications/{$applicationId}");
    }

    protected function resolveBucket(string $path): string
    {
        foreach ($this->bucketMap as $prefix => $bucket) {
            if (str_starts_with($path, $prefix)) {
                return $bucket;
            }
        }

        if (str_starts_with($path, 'profiles') || str_starts_with($path, 'events') || str_starts_with($path, 'documents') || str_starts_with($path, 'ids')) {
            $parts = explode('/', $path);

            return $parts[0];
        }

        return 'attachments';
    }
}
