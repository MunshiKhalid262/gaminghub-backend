<?php

namespace App\Contracts;

interface Nomineable
{
    /**
     * Return the standardized data needed for the Awards UI.
     * * @return array{title: string, image: string|null, url: string}
     */
    public function getAwardDisplayData(): array;
}
