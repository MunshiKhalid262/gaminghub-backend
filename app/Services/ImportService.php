<?php

namespace App\Services;

use App\Imports\Contracts\Importable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Log;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

class ImportService
{
    public function validateFileStructure(UploadedFile $file, array $expectedHeaders): array
    {
        try {
            $spreadsheet = IOFactory::load($file->getPathname());
            $worksheet = $spreadsheet->getActiveSheet();

            $headers = $this->extractHeaders($worksheet);

            return $this->validateHeaders($headers, $expectedHeaders);

        } catch (\Exception $e) {
            return [
                'valid' => false,
                'errors' => ['Failed to read file: ' . $e->getMessage()],
            ];
        }
    }

    private function extractHeaders(Worksheet $worksheet): array
    {
        $headers = [];

        foreach ($worksheet->getRowIterator(1, 1) as $row) {
            foreach ($row->getCellIterator() as $cell) {
                $header = trim($cell->getCalculatedValue());
                if (!empty($header)) {
                    $headers[] = strtolower($header);
                }
            }
            break;
        }

        return $headers;
    }

    private function validateHeaders(array $actualHeaders, array $expectedHeaders): array
    {
        $missingHeaders = array_diff($expectedHeaders, $actualHeaders);
        $extraHeaders = array_diff($actualHeaders, $expectedHeaders);

        $errors = [];

        if (!empty($missingHeaders)) {
            $errors[] = 'Missing required columns: ' . implode(', ', $missingHeaders);
        }

        if (!empty($extraHeaders)) {
            $errors[] = 'Unexpected columns: ' . implode(', ', $extraHeaders);
        }

        return [
            'valid' => empty($errors),
            'errors' => $errors,
            'missing_headers' => array_values($missingHeaders),
            'extra_headers' => array_values($extraHeaders),
            'found_headers' => $actualHeaders
        ];
    }

    public function getImportStats(Importable $import): array
    {
        return [
            'model' => $import->getModelClass(),
            'expected_headers' => $import->getExpectedHeaders(),
            'validation_rules' => $import->getValidationRules(),
        ];
    }
}
