<?php

namespace App\Http\Controllers\API;

use App\Services\ImportService;
use App\Services\TranslationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Maatwebsite\Excel\Facades\Excel;

abstract class BaseImportController
{
    protected ImportService $importService;
    protected TranslationService $translationService;
    protected string $importClass;

    public function __construct(ImportService $importService, TranslationService $translationService)
    {
        $this->importService = $importService;
        $this->translationService = $translationService;
    }

    public function import(Request $request): JsonResponse
    {
        Log::debug(__METHOD__ . " : Starting import process");

        try {
            $request->validate([
                'file' => 'required|file|mimes:xlsx,xls,csv|max:10240',
            ]);

            $file = $request->file('file');
            $importInstance = new $this->importClass();

            // Validate file structure
            $structureValidation = $this->importService->validateFileStructure(
                $file,
                $importInstance->getExpectedHeaders()
            );

            if (!$structureValidation['valid']) {
                Log::warning(__METHOD__ . " : File structure validation failed");
                return $this->importError($this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'), 422, $structureValidation);
            }

            // Execute import
            $importResult = Excel::import($importInstance, $file);

            $results = array_merge(
                $importInstance->getImportResults(),
                $this->importService->getImportStats($importInstance)
            );

            Log::info(__METHOD__ . " : Import completed", [
                'imported_count' => $results['imported_count'],
                'error_count' => $results['error_count']
            ]);

            if ($results['error_count'] > 0) {
                return $this->importSuccessWithErrors($results);
            }

            return $this->importSuccess($results);

        } catch (\Illuminate\Validation\ValidationException $e) {
            Log::error(__METHOD__ . " : Validation failed", ['errors' => $e->errors()]);
            return $this->importError($this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'), 422, $e->errors());
        } catch (\Exception $e) {
            Log::error(__METHOD__ . " : Import failed", ['error' => $e->getMessage()]);
            return $this->importError($this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'), 500);
        }
    }

    protected function importSuccess(array $data): JsonResponse
    {
        return response()->json([
            'success' => true,
            'message' => 'Import completed successfully', // TODO: Add to translation files
            'data' => $data
        ]);
    }

    protected function importSuccessWithErrors(array $data): JsonResponse
    {
        return response()->json([
            'success' => true,
            'message' => 'Import completed with some errors', // TODO: Add to translation files
            'data' => $data
        ], 207);
    }

    protected function importError(string $message, int $code, array $errors = []): JsonResponse
    {
        $response = [
            'success' => false,
            'message' => $message,
        ];

        if (!empty($errors)) {
            $response['errors'] = $errors;
        }

        return response()->json($response, $code);
    }
}
