<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class StoreAwardCategoryRequest extends FormRequest
{
    public function authorize(): bool
    {
        // Set to true assuming admin middleware handles access, or add specific gate logic here
        return true;
    }

    public function rules(): array
    {
        return [
            'name'                  => ['required', 'string', 'max:255'],
            'module_type'           => ['required', 'string', 'max:255', 'in:creator,author,community,game,tournament,podcast'], // Adjust as needed for valid module types
            'visibility_start_date' => ['required', 'date'],
            'visibility_end_date'   => ['required', 'date', 'after:visibility_start_date'],

            // Voting dates must be within the visibility window and logically sequential
            'voting_start_date'     => ['required', 'date', 'after_or_equal:visibility_start_date', 'before:visibility_end_date'],
            'voting_end_date'       => ['required', 'date', 'after:voting_start_date', 'before_or_equal:visibility_end_date'],
        ];
    }
}
