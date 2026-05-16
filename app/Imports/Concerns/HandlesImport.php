<?php

namespace App\Imports\Concerns;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;

trait HandlesImport
{
    protected int $importedCount = 0;
    protected array $errors = [];
    protected array $skippedRows = [];
    protected array $successfulRows = [];

    public function processImport(array $data): array
    {
        DB::beginTransaction();

        try {
            foreach ($data as $index => $row) {
                $rowNumber = $index + 1;
                $result = $this->processSingleRow($row, $rowNumber);

                if ($result['success']) {
                    $this->importedCount++;
                    $this->successfulRows[] = $result['data'];
                } elseif ($result['skipped']) {
                    $this->skippedRows[] = $result['data'];
                } else {
                    $this->errors[] = $result['data'];
                }
            }

            DB::commit();

            return $this->getImportResults();

        } catch (\Exception $e) {
            DB::rollBack();
            Log::error("Import transaction failed: " . $e->getMessage());
            throw $e;
        }
    }

    protected function processSingleRow(array $row, int $rowNumber): array
    {
        try {
            // Skip empty rows
            if ($this->isEmptyRow($row)) {
                return [
                    'success' => false,
                    'skipped' => true,
                    'data' => [
                        'row' => $rowNumber,
                        'reason' => 'Empty row',
                        'data' => $row
                    ]
                ];
            }

            // Validate row data
            $validation = $this->validateRowData($row, $rowNumber);
            if (!$validation['valid']) {
                return [
                    'success' => false,
                    'skipped' => false,
                    'data' => [
                        'row' => $rowNumber,
                        'errors' => $validation['errors'],
                        'data' => $row
                    ]
                ];
            }

            // Process the row
            $result = $this->processRow($row, $rowNumber);

            return [
                'success' => true,
                'skipped' => false,
                'data' => [
                    'row' => $rowNumber,
                    'data' => $result,
                    'model_id' => $result['id'] ?? null
                ]
            ];

        } catch (\Exception $e) {
            return [
                'success' => false,
                'skipped' => false,
                'data' => [
                    'row' => $rowNumber,
                    'errors' => [$e->getMessage()],
                    'data' => $row
                ]
            ];
        }
    }

    protected function validateRowData(array $row, int $rowNumber): array
    {
        $validator = Validator::make($row, $this->getValidationRules());

        if ($validator->fails()) {
            return [
                'valid' => false,
                'errors' => $validator->errors()->all()
            ];
        }

        return ['valid' => true, 'errors' => []];
    }

    protected function isEmptyRow(array $row): bool
    {
        // Check if all values are empty
        $nonEmptyValues = array_filter($row, function ($value) {
            return !empty(trim($value ?? ''));
        });

        return empty($nonEmptyValues);
    }

    public function getImportResults(): array
    {
        return [
            'imported_count' => $this->importedCount,
            'error_count' => count($this->errors),
            'skipped_count' => count($this->skippedRows),
            'total_processed' => $this->importedCount + count($this->errors) + count($this->skippedRows),
            'errors' => $this->errors,
            'skipped_rows' => $this->skippedRows,
            'successful_rows' => $this->successfulRows,
        ];
    }
}
