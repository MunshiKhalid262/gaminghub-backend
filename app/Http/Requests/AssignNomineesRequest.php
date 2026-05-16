<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class AssignNomineesRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        // If category_id is passed as a route parameter instead of the payload, 
        // you can access it using `$this->route('category')` in the controller instead, 
        // but it is included here as requested for strict validation.
        return [
            'category_id'     => ['required', 'uuid', 'exists:award_categories,id'],
            'reference_type' => ['required', 'string', 'in:game,tournament,community,creator,author,podcast'],
            'reference_ids'   => ['required', 'array', 'min:1'],
            'reference_ids.*' => ['required', 'uuid'],
        ];
    }
}
