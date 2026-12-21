<?php

namespace App\Contracts;

use Illuminate\Http\UploadedFile;

interface StorageServiceInterface
{
    public function uploadImage(UploadedFile $file, string $bucket, ?string $path = null): string;

    public function uploadDocument(UploadedFile $file, string $bucket, ?string $path = null): string;

    public function deleteFile(string $url, string $bucket): bool;

    public function replaceFile(string $oldUrl, UploadedFile $newFile, string $bucket, ?string $path = null): string;

    public function generatePublicUrl(string $key, string $bucket): string;

    /**
     * A short-lived URL for an object that must not be publicly reachable.
     *
     * Returns null when a URL cannot be produced; callers must treat null as
     * "not available" rather than falling back to a permanent public URL.
     */
    public function temporaryUrl(string $key, string $bucket, int $ttlSeconds = 900): ?string;

    public function getBucketUrl(string $bucket): string;

    public function fileExists(string $key, string $bucket): bool;

    /** @return array<string, mixed>|null */
    public function getFileMetadata(string $key, string $bucket): ?array;
}
