<?php

namespace App\Services;

use Intervention\Image\ImageManager;
use Intervention\Image\Drivers\Gd\Driver; // Use Imagick\Driver if your server has Imagick
use Illuminate\Http\UploadedFile;

class ImageService
{
    protected ImageManager $manager;

    public function __construct()
    {
        // Initialize the image manager with the GD driver (standard on most PHP servers)
        $this->manager = new ImageManager(new Driver());
    }

    /**
     * Process, resize, and convert an image to WebP.
     *
     * @param UploadedFile $file The raw uploaded file
     * @param int $maxWidth Maximum width
     * @param int $maxHeight Maximum height
     * @param int $quality Quality from 0 to 100 (80 is the sweet spot for WebP)
     * @return string The raw binary string of the optimized image
     */
    public function optimize(UploadedFile $file, int $maxWidth, int $maxHeight, int $quality = 80): string
    {
        return $this->optimizeForUpload($file, $maxWidth, $maxHeight, $quality)['content'];
    }

    /**
     * @return array{content:string,mime_type:string,extension:string}
     */
    public function optimizeForUpload(
        UploadedFile $file,
        int $maxWidth,
        int $maxHeight,
        int $quality = 80
    ): array {
        $image = $this->manager->read($file->getRealPath());
        $image->scaleDown(width: $maxWidth, height: $maxHeight);

        // Prefer WebP when GD supports it
        if (function_exists('imagewebp')) {
            $encoded = $image->toWebp(quality: $quality);
            return [
                'content' => $encoded->toString(),
                'mime_type' => 'image/webp',
                'extension' => 'webp',
            ];
        }

        // Fallback to JPEG when supported
        if (function_exists('imagejpeg')) {
            $encoded = $image->toJpeg(quality: $quality);
            return [
                'content' => $encoded->toString(),
                'mime_type' => 'image/jpeg',
                'extension' => 'jpg',
            ];
        }

        // Final fallback for servers without GD encoders: upload original binary unchanged.
        $raw = file_get_contents($file->getRealPath());
        $mime = $file->getMimeType() ?: 'application/octet-stream';
        $ext = strtolower($file->getClientOriginalExtension() ?: 'bin');

        return [
            'content' => $raw !== false ? $raw : '',
            'mime_type' => $mime,
            'extension' => $ext,
        ];
    }
}
