<?php
namespace App\Services\Storage;

interface StorageContract
{
    public function put(string $path, $content, array $options = []): bool;
    public function putFile(string $path, \Illuminate\Http\UploadedFile $file): string; // returns key
    public function url(string $key): string;
    public function presignedUploadUrl(string $key, int $expires = 3600): array; // upload url + fields for form
    public function presignedDownloadUrl(string $key, int $expires = 3600): string;
    public function delete(string $key): bool;
}
