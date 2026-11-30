<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class BulkExchangeRateRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     *
     * @return bool
     */
    public function authorize()
    {
        return true;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array
     */
    public function rules()
    {
        return [
            'currencies' => [
                'required',
                'array',
            ],
            'currencies.*.id' => [
                'required',
                'numeric',
                Rule::exists('currencies', 'id'),
            ],
            'currencies.*.exchange_rate' => [
                'required',
                'numeric',
            ]
        ];
    }
}
