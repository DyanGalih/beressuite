<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class CustomFieldRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     *
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     */
    public function rules(): array
    {
        return [
            'name' => 'required',
            'label' => 'required',
            'model_type' => 'required',
            'order' => 'required',
            'type' => 'required',
            'is_required' => 'required|boolean',
            'options' => 'array',
            'placeholder' => 'string|nullable',
        ];
    }

    public function getCreateCustomFieldPayload(int|string $companyId): array
    {
        $data = $this->validated();
        $data[getCustomFieldValueKey($this->type)] = $this->input('default_answer');
        $data['company_id'] = $companyId;
        $data['slug'] = clean_slug($this->model_type, $this->name, 0, $companyId);

        return $data;
    }

    public function getUpdateCustomFieldPayload(): array
    {
        $data = $this->validated();
        $data[getCustomFieldValueKey($this->type)] = $this->input('default_answer');

        return $data;
    }
}
