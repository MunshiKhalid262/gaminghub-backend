<?php

namespace App\Services\Search\Support;

class ResultNormalizer
{
    /**
     * Normalize model into unified response format
     */
    public function normalize($model, string $type): array
    {
        // Reuse your existing method
        $data = $model->getAwardDisplayData();

        return [
            'id' => $data['id'] ?? null,
            'title' => $data['title'] ?? '',
            'description' => $data['description'] ?? '',
            'image' => $data['image'] ?? null,
            'slug' => $data['slug'] ?? null,
            'type' => $type,
        ];
    }
}
