<?php

namespace App\Http\Requests;

use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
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
                        ->where(function (Builder $query) {
                            $query->where('owner_id', $this->user()->id);

                            if ($this->getMethod() == 'PUT') {
                                $query->orWhereIn(
                                    'id',
                                    $this->route('user')->companies()->pluck('companies.id')
                                );
                            }
                        }),
                ];
            }),
            'companies.*.role' => Rule::forEach(function ($value, $attribute) {
                $companyId = $this->input(preg_replace('/\.role$/', '.id', $attribute));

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

    public function getCompaniesPayload(): array
    {
        $companies = collect($this->validated()['companies']);

        if ($this->getMethod() != 'PUT') {
            return $companies->all();
        }

        $user = $this->route('user');
        $unmanagedCompanies = $user->companies()
            ->where(function (EloquentBuilder $query) {
                $query->whereNull('owner_id')
                    ->orWhere('owner_id', '<>', $this->user()->id);
            })
            ->get()
            ->map(function ($company) use ($user) {
                return [
                    'id' => $company->id,
                    'role' => $user->roles->firstWhere('scope', $company->id)->name,
                ];
            });

        return $companies
            ->reject(fn (array $company) => $unmanagedCompanies->contains('id', $company['id']))
            ->concat($unmanagedCompanies)
            ->values()
            ->all();
    }
}
