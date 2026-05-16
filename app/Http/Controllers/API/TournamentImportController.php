<?php

namespace App\Http\Controllers\API;

use App\Imports\TournamentsImport;
use App\Services\ImportService;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;

class TournamentImportController extends BaseImportController
{
    protected string $importClass = TournamentsImport::class;

    public function __construct(ImportService $importService)
    {
        parent::__construct($importService);
    }

    /**
     * Handle tournament import
     */
    public function import(Request $request): JsonResponse
    {
        return parent::import($request);
    }
}
