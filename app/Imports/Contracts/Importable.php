<?php

namespace App\Imports\Contracts;

interface Importable
{
    public function getExpectedHeaders(): array;
    public function getValidationRules(): array;
    public function processRow(array $row, int $rowNumber): array;
    public function getModelClass(): string;
}
