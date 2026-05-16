<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class UpdateAwardCategoryRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'name'                  => ['sometimes', 'string', 'max:255'],
            'module_type'           => ['sometimes', 'string', 'max:255'],
            'visibility_start_date' => ['sometimes', 'date'],
            'visibility_end_date'   => ['sometimes', 'date', 'after:visibility_start_date'],

            'voting_start_date'     => ['sometimes', 'date', 'after_or_equal:visibility_start_date', 'before:visibility_end_date'],
            'voting_end_date'       => ['sometimes', 'date', 'after:voting_start_date', 'before_or_equal:visibility_end_date'],
        ];
    }
}
