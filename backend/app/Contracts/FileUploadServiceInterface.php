<?php

namespace App\Contracts;

use Illuminate\Http\UploadedFile;

interface FileUploadServiceInterface
{
    public function upload(UploadedFile $file, string $path): string;

    public function delete(?string $path): bool;

    public function url(string $path): ?string;

    /**
     * A short-lived URL for a private object (identity documents).
     */
    public function temporaryUrl(string $path): ?string;

    public function uploadProfileImage(UploadedFile $file): string;

    public function uploadEventImage(UploadedFile $file): string;

    public function uploadIdImage(UploadedFile $file, string $applicationId): string;

    public function uploadDocumentFile(UploadedFile $file, string $applicationId): string;

    public function publicDisk(): string;

    public function uploadsDisk(): string;
}
