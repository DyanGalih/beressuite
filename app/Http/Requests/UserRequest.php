<?php

namespace App\Http\Requests;

use Illuminate\Database\Query\Builder;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UserRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $rules = [
            'name' => [
                'required',
            ],
            'email' => [
                'required',
                'email',
                Rule::unique('users'),
            ],
            'phone' => [
                'nullable',
            ],
            'password' => [
                'required',
                'min:8',
            ],
            'companies' => [
                'required',
                'array',
            ],
            'companies.*.id' => Rule::forEach(function ($value) {
                return [
                    'required',
                    'integer',
                    Rule::exists('companies', 'id')
                        ->where('owner_id', $this->user()->id),
                ];
            }),
            'companies.*.role' => Rule::forEach(function ($value, $attribute) {
                $companyId = $this->input(str_replace('.role', '.id', $attribute));

                return [
                    'required',
                    'string',
                    Rule::exists('roles', 'name')
                        ->where(function (Builder $query) use ($companyId) {
                            $query->where('scope', $companyId);
                        }),
                ];
            }),
        ];

        if ($this->getMethod() == 'PUT') {
            $rules['email'] = [
                'required',
                'email',
                Rule::unique('users')->ignore($this->user),
            ];
            $rules['password'] = [
                'nullable',
                'min:8',
            ];
        }

        return $rules;
    }

    public function getUserPayload(): array
    {
        return collect($this->validated())
            ->merge([
                'creator_id' => $this->user()->id,
            ])
            ->toArray();
    }
}
