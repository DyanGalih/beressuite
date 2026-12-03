<?php

namespace App\Http\Requests;

use App\Models\PersonalAccessToken;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;

class ProfileRequest extends FormRequest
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
            'name' => [
                'required',
            ],
            'password' => [
                'nullable',
                'min:8',
                function ($attribute, $value, $fail) {
                    if ($this->isPersonalAccessToken()) {
                        $fail('Password changes are not allowed with an API token.');
                    }
                },
            ],
            'current_password' => [
                'required_with:password',
                'current_password:sanctum',
            ],
            'email' => [
                'required',
                'email',
                Rule::unique('users')->ignore(Auth::id(), 'id'),
                function ($attribute, $value, $fail) {
                    if ($this->isPersonalAccessToken() && $value !== $this->user()->email) {
                        $fail('Email changes are not allowed with an API token.');
                    }
                },
            ],
        ];
    }

    private function isPersonalAccessToken(): bool
    {
        return $this->user()?->currentAccessToken() instanceof PersonalAccessToken;
    }
}
