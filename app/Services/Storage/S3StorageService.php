<?php

namespace App\Services\Storage;

use Illuminate\Support\Facades\Storage;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Log;

class S3StorageService implements StorageContract
{
    public function put(string $path, $content, array $options = []): bool
    {
        return Storage::disk('s3')->put($path, $content, $options);
    }

    public function putFile(string $path, UploadedFile $file): string
    {
        // Generate a unique filename
        $filename = uniqid() . '.' . $file->getClientOriginalExtension();

        // Store the file at the path without adding nested "basename"
        $key = $path . '/' . $filename;

        Storage::disk('s3')->put($key, file_get_contents($file));

        return $key;
    }

    public function putVideo(string $path, UploadedFile $file): string
    {
        $filename = uniqid() . '.' . $file->getClientOriginalExtension();
        $key = trim($path, '/') . '/' . $filename;

        $success = Storage::disk('s3')->put(
            $key,
            fopen($file->getRealPath(), 'r'),
            [
                'ContentType' => $file->getMimeType(),
            ]
        );

        if (!$success) {
            throw new \Exception("Failed to upload media file to S3: " . $key);
        }

        return $key;
    }

    /**
     * Upload file with original filename (for logs).
     */
    public function putFileWithName(string $path, UploadedFile $file): string
    {
        // Use the original filename instead of generating a random one
        $filename = $file->getClientOriginalName();

        // Build the S3 key
        $key = $path . '/' . $filename;

        // Upload to S3
        Storage::disk('s3')->put($key, file_get_contents($file));

        return $key;
    }


    public function url(string $key): string
    {
        // If using CloudFront, return cloudfront url; else use Storage url
        return Storage::disk('s3')->url($key);
    }

    public function presignedUploadUrl(string $key, int $expires = 3600): array
    {
        $s3 = Storage::disk('s3')->getAdapter()->getClient();
        $cmd = $s3->getCommand('PutObject', [
            'Bucket' => config('filesystems.disks.s3.bucket'),
            'Key' => $key,
            'ACL' => 'private',
        ]);

        $request = $s3->createPresignedRequest($cmd, "+{$expires} seconds");
        return [
            'url' => (string) $request->getUri(),
            'method' => 'PUT',
        ];
    }

    public function presignedDownloadUrl(string $key, int $expires = 3600): string
    {
        try {
            return Storage::disk('s3')->temporaryUrl($key, now()->addSeconds($expires));
        } catch (\Throwable $e) {
            Log::error("Failed generating temp URL for key [{$key}]: " . $e->getMessage());
            return null; // fallback to null instead of breaking
        }
    }

    public function delete(string $key): bool
    {
        try {
            return Storage::disk('s3')->delete($key);
        } catch (\Throwable $e) {
            Log::error("Failed deleting S3 key [{$key}]: " . $e->getMessage());
            return false;
        }
    }

    public function uploadPublic(UploadedFile $file, string $directory): string
    {
        $filename = uniqid('', true) . '.' . $file->getClientOriginalExtension();
        $key = trim($directory, '/') . '/' . $filename;

        Storage::disk('s3')->put(
            $key,
            file_get_contents($file),
            [
                'visibility' => 'public',
                'ContentType' => $file->getMimeType(),
            ]
        );

        return $key;
    }

    public function publicUrl(string $key): string
    {
        return Storage::disk('s3')->url($key);
    }
}
