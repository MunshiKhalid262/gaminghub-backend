<?php

namespace App\Http\Controllers\API;

use App\Imports\GamesImport;
use App\Services\ImportService;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;

class GameImportController extends BaseImportController
{
    protected string $importClass = GamesImport::class;

    public function __construct(ImportService $importService)
    {
        parent::__construct($importService);
    }

    /**
     * Handle game import
     */
    public function import(Request $request): JsonResponse
    {
        return parent::import($request);
    }
}
