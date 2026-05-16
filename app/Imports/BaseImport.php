<?php

namespace App\Imports;

use App\Imports\Contracts\Importable;
use App\Imports\Concerns\HandlesImport;
use Illuminate\Support\Collection;
use Maatwebsite\Excel\Concerns\ToCollection;
use Maatwebsite\Excel\Concerns\WithHeadingRow;
use Maatwebsite\Excel\Concerns\WithValidation;

abstract class BaseImport implements Importable, ToCollection, WithHeadingRow, WithValidation
{
    use HandlesImport;

    public function collection(Collection $rows)
    {
        $data = $rows->map(function ($row) {
            return $row->toArray();
        })->toArray();

        $this->processImport($data);

        return null;
    }

    public function rules(): array
    {
        return $this->getValidationRules();
    }

    public function customValidationMessages(): array
    {
        return $this->getCustomValidationMessages();
    }

    protected function getCustomValidationMessages(): array
    {
        return [];
    }

    /**
     * Helper method to parse comma-separated values
     */
    protected function parseCommaSeparatedValues(string $valuesString): array
    {
        return array_filter(array_map('trim', explode(',', $valuesString)));
    }

    /**
     * Helper method to validate and get valid IDs for many-to-many relationships
     */
    protected function getValidRelatedIds(array $inputIds, string $modelClass, string $relationName = ''): array
    {
        $validIds = $modelClass::whereIn('id', $inputIds)->pluck('id')->toArray();

        $invalidIds = array_diff($inputIds, $validIds);
        if (!empty($invalidIds)) {
            throw new \Exception("Invalid {$relationName} IDs: " . implode(', ', $invalidIds));
        }

        return $validIds;
    }

    /**
     * Helper method to convert string boolean to actual boolean
     */
    protected function toBoolean($value): bool
    {
        if (is_bool($value))
            return $value;
        if (is_int($value))
            return $value === 1;

        $value = strtolower(trim($value));
        return in_array($value, ['true', '1', 'yes', 'on', 'y']);
    }
}
