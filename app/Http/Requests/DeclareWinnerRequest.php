<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class DeclareWinnerRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'category_id' => ['required', 'uuid', 'exists:award_categories,id'],
            'nominee_id'  => ['required', 'uuid', 'exists:award_nominees,id'],
            'action'      => ['nullable', 'in:declare,remove']
        ];
    }
}
