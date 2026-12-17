<?php

namespace App\Http\Requests;

use App\Models\CompanySetting;
use App\Models\Customer;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class PaymentRequest extends FormRequest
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
            'use_custom_number' => [
                'sometimes',
                'boolean',
            ],
            'payment_date' => [
                'required',
            ],
            'customer_id' => [
                'required',
                Rule::exists('customers', 'id')
                    ->where('company_id', $this->header('company')),
            ],
            'exchange_rate' => [
                'nullable',
            ],
            'amount' => [
                'required',
            ],
            'invoice_id' => [
                'nullable',
                Rule::exists('invoices', 'id')
                    ->where('company_id', $this->header('company')),
            ],
            'payment_method_id' => [
                'nullable',
                Rule::exists('payment_methods', 'id')
                    ->where('company_id', $this->header('company')),
            ],
            'notes' => [
                'nullable',
            ],
        ];

        if ($this->isMethod('POST') && $this->boolean('use_custom_number')) {
            $rules['payment_number'] = [
                'required',
                'string',
                'max:255',
                Rule::unique('payments')->where('company_id', $this->header('company')),
            ];
        }

        if ($this->isMethod('PUT')) {
            $rules['payment_number'] = [
                'required',
                'string',
                'max:255',
                Rule::unique('payments')
                    ->ignore($this->route('payment')->id)
                    ->where('company_id', $this->header('company')),
            ];
        }

        $companyCurrency = CompanySetting::getSetting('currency', $this->header('company'));

        $customer = Customer::whereCompany($this->header('company'))->find($this->customer_id);

        if ($customer && $companyCurrency) {
            if ((string) $customer->currency_id !== $companyCurrency) {
                $rules['exchange_rate'] = [
                    'required',
                ];
            }
        }

        return $rules;
    }

    public function getPaymentPayload(): array
    {
        $company_currency = CompanySetting::getSetting('currency', $this->header('company'));
        $current_currency = $this->currency_id;
        $currency = Customer::whereCompany($this->header('company'))->find($this->customer_id)?->currency_id ?? $current_currency;
        $exchange_rate = (string) $company_currency !== (string) $currency ? ($this->exchange_rate ?? 1) : 1;

        return collect($this->validated())
            ->merge([
                'creator_id' => $this->user()->id,
                'company_id' => $this->header('company'),
                'exchange_rate' => $exchange_rate,
                'base_amount' => $this->amount * $exchange_rate,
                'currency_id' => $currency,
            ])
            ->toArray();
    }
}
