<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ItemsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'name' => [
                'required',
            ],
            'price' => [
                'required',
            ],
            'unit_id' => [
                'nullable',
                Rule::exists('units', 'id')
                    ->where('company_id', $this->header('company')),
            ],
            'description' => [
                'nullable',
            ],
            'taxes.*.tax_type_id' => [
                'nullable',
                Rule::exists('tax_types', 'id')
                    ->where('company_id', $this->header('company')),
            ],
        ];
    }
}
