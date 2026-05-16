<?php

namespace App\Services;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

class BulkImportService
{
    /**
     * Import data from CSV/Excel file with recursive processing
     * 
     * @param UploadedFile $file
     * @param string $modelClass
     * @param array $fillableFields Fields to import (excludes external table fields)
     * @param array $validationRules
     * @param callable|null $beforeCreate Callback before creating record
     * @param callable|null $afterCreate Callback after creating record
     * @return array
     */
    public function import(
        UploadedFile $file,
        string $modelClass,
        array $fillableFields,
        array $validationRules,
        ?callable $beforeCreate = null,
        ?callable $afterCreate = null
    ): array {
        $importedCount = 0;
        $errorCount = 0;
        $errors = [];
        $successful = [];

        try {
            // Read file
            $spreadsheet = IOFactory::load($file->getPathname());
            $worksheet = $spreadsheet->getActiveSheet();
            
            // Get headers from first row
            $headers = $this->extractHeaders($worksheet);
            
            // Get all rows (skip header row)
            $rows = $this->extractRows($worksheet, $headers);
            
            // Process rows recursively one by one
            $this->processRowsRecursively(
                $rows,
                0,
                $modelClass,
                $fillableFields,
                $validationRules,
                $headers,
                $beforeCreate,
                $afterCreate,
                $importedCount,
                $errorCount,
                $errors,
                $successful
            );

            return [
                'imported_count' => $importedCount,
                'error_count' => $errorCount,
                'successful' => $successful,
                'errors' => $errors,
            ];

        } catch (\Exception $e) {
            Log::error('BulkImportService: Import failed', [
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString()
            ]);
            
            return [
                'imported_count' => $importedCount,
                'error_count' => $errorCount + 1,
                'successful' => $successful,
                'errors' => array_merge($errors, [[
                    'row' => 'general',
                    'errors' => [$e->getMessage()],
                    'data' => []
                ]]),
            ];
        }
    }

    /**
     * Recursively process rows one by one
     */
    private function processRowsRecursively(
        array $rows,
        int $index,
        string $modelClass,
        array $fillableFields,
        array $validationRules,
        array $headers,
        ?callable $beforeCreate,
        ?callable $afterCreate,
        int &$importedCount,
        int &$errorCount,
        array &$errors,
        array &$successful
    ): void {
        // Base case: all rows processed
        if ($index >= count($rows)) {
            return;
        }

        $row = $rows[$index];
        $rowNumber = $index + 2; // +2 because header is row 1 and arrays are 0-indexed

        try {
            // Convert row to associative array
            $rowData = [];
            foreach ($headers as $colIndex => $header) {
                $header = strtolower(trim($header));
                if (isset($row[$colIndex])) {
                    $rowData[$header] = trim($row[$colIndex] ?? '');
                }
            }

            // Skip empty rows
            if (empty(array_filter($rowData))) {
                // Continue to next row
                $this->processRowsRecursively(
                    $rows,
                    $index + 1,
                    $modelClass,
                    $fillableFields,
                    $validationRules,
                    $headers,
                    $beforeCreate,
                    $afterCreate,
                    $importedCount,
                    $errorCount,
                    $errors,
                    $successful
                );
                return;
            }

            // Validate row data
            $validator = Validator::make($rowData, $validationRules);
            
            if ($validator->fails()) {
                $errorCount++;
                $errors[] = [
                    'row' => $rowNumber,
                    'errors' => $validator->errors()->all(),
                    'data' => $rowData
                ];
                
                // Continue to next row
                $this->processRowsRecursively(
                    $rows,
                    $index + 1,
                    $modelClass,
                    $fillableFields,
                    $validationRules,
                    $headers,
                    $beforeCreate,
                    $afterCreate,
                    $importedCount,
                    $errorCount,
                    $errors,
                    $successful
                );
                return;
            }

            // Filter only fillable fields
            $modelData = [];
            foreach ($fillableFields as $field) {
                if (isset($rowData[$field])) {
                    $value = $rowData[$field];
                    
                    // Type casting
                    if (in_array($field, ['team_size', 'max_teams', 'prize_pool_target', 'download_count'])) {
                        $value = (int) $value;
                    } elseif (in_array($field, ['deadline', 'release_date'])) {
                        $value = $value ? date('Y-m-d', strtotime($value)) : null;
                    } elseif (in_array($field, ['in_app_purchases', 'active'])) {
                        // Convert to boolean
                        $value = filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
                        if ($value === null) {
                            $value = false; // Default to false if invalid
                        }
                    }
                    
                    $modelData[$field] = $value;
                }
            }

            // Before create callback
            if ($beforeCreate) {
                $modelData = $beforeCreate($modelData, $rowData) ?? $modelData;
            }

            // Create record in separate transaction to avoid losing other records
            try {
                DB::beginTransaction();
                $model = $modelClass::create($modelData);
                
                // After create callback
                if ($afterCreate) {
                    $afterCreate($model, $modelData);
                }
                
                DB::commit();
                
                $importedCount++;
                $successful[] = [
                    'row' => $rowNumber,
                    'id' => $model->id,
                    'name' => $model->name ?? $model->alias ?? 'N/A',
                ];
            } catch (\Exception $e) {
                DB::rollBack();
                throw $e; // Re-throw to be caught by outer catch
            }

        } catch (\Exception $e) {
            $errorCount++;
            $errors[] = [
                'row' => $rowNumber,
                'errors' => [$e->getMessage()],
                'data' => $rowData ?? []
            ];
            
            Log::error("BulkImportService: Error processing row {$rowNumber}", [
                'error' => $e->getMessage(),
                'row_data' => $rowData ?? []
            ]);
        }

        // Recursively process next row
        $this->processRowsRecursively(
            $rows,
            $index + 1,
            $modelClass,
            $fillableFields,
            $validationRules,
            $headers,
            $beforeCreate,
            $afterCreate,
            $importedCount,
            $errorCount,
            $errors,
            $successful
        );
    }

    /**
     * Extract headers from first row
     */
    private function extractHeaders(Worksheet $worksheet): array
    {
        $headers = [];
        $row = $worksheet->getRowIterator(1, 1)->current();
        
        if ($row) {
            foreach ($row->getCellIterator() as $cell) {
                $header = trim($cell->getCalculatedValue());
                if (!empty($header)) {
                    $headers[] = strtolower($header);
                }
            }
        }
        
        return $headers;
    }

    /**
     * Extract all data rows (excluding header)
     */
    private function extractRows(Worksheet $worksheet, array $headers): array
    {
        $rows = [];
        $rowIterator = $worksheet->getRowIterator(2); // Start from row 2 (skip header)
        
        foreach ($rowIterator as $row) {
            $rowData = [];
            $cellIterator = $row->getCellIterator();
            
            foreach ($cellIterator as $colIndex => $cell) {
                $rowData[] = $cell->getCalculatedValue();
            }
            
            // Only add non-empty rows
            if (!empty(array_filter($rowData))) {
                $rows[] = $rowData;
            }
        }
        
        return $rows;
    }
}

