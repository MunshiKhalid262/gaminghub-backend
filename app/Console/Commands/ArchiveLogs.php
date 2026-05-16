<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Carbon\Carbon;
use App\Services\Storage\S3StorageService;
use Illuminate\Http\UploadedFile;

class ArchiveLogs extends Command
{
    protected $signature = 'logs:archive';
    protected $description = 'Archive or delete old logs depending on environment';

    protected S3StorageService $storage;

    public function __construct(S3StorageService $storage)
    {
        parent::__construct();
        $this->storage = $storage;
    }

    public function handle()
    {
        $logPath = storage_path('logs');
        $files = glob($logPath . '/*.log');

        // Load retention days from env/config
        $localDays = (int) env('LOG_RETENTION_LOCAL', 7);
        $prodDays = (int) env('LOG_RETENTION_PROD', 15);

        foreach ($files as $file) {
            $filename = basename($file);
            $fileDate = $this->extractDateFromFilename($filename);

            if (!$fileDate) {
                continue;
            }

            $fileAge = Carbon::parse($fileDate);

            if (app()->environment('production')) {
                // Archive logs older than PROD retention
                if ($fileAge->lt(now()->subDays($prodDays))) {
                    // Determine folder: rest-api or laravel
                    $logType = str_contains($filename, 'rest-api') ? 'rest-api' : 'laravel';
                    $s3Path = "logs/{$logType}";

                    // Wrap file for putFile
                    $uploadedFile = new UploadedFile(
                        $file,
                        $filename,
                        'text/plain',
                        null,
                        true
                    );

                    // Store in S3 with original filename
                    $this->storage->putFileWithName($s3Path, $uploadedFile, $filename);

                    unlink($file);
                    $this->info("Archived {$filename} to S3 → {$s3Path}/{$filename}");
                }
            } else {
                // Local/staging → delete logs older than LOCAL retention
                if ($fileAge->lt(now()->subDays($localDays))) {
                    unlink($file);
                    $this->info("Deleted {$filename} (older than {$localDays} days)");
                }
            }
        }
    }

    private function extractDateFromFilename($filename)
    {
        // Matches laravel-2025-09-12.log → 2025-09-12
        if (preg_match('/(\d{4}-\d{2}-\d{2})/', $filename, $matches)) {
            return $matches[1];
        }
        return null;
    }
}
