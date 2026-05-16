<?php

namespace App\Providers;

use App\Services\ImportService;
use Illuminate\Support\ServiceProvider;

class ImportServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(ImportService::class, function ($app) {
            return new ImportService();
        });
    }
}
