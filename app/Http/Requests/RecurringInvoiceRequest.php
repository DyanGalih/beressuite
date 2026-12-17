<?php

namespace App\Http\Requests;

use App\Models\CompanySetting;
use App\Models\Customer;
use App\Models\RecurringInvoice;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class RecurringInvoiceRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $companyCurrency = CompanySetting::getSetting('currency', $this->header('company'));

        $rules = [
            'starts_at' => [
                'required'
            ],
            'send_automatically' => [
                'required',
                'boolean'
            ],
            'customer_id' => [
                'required',
                Rule::exists('customers', 'id')
                    ->where('company_id', $this->header('company')),
            ],
            'exchange_rate' => [
                'nullable'
            ],
            'discount' => [
                'required',
            ],
            'discount_val' => [
                'required',
            ],
            'sub_total' => [
                'required',
            ],
            'total' => [
                'required',
            ],
            'tax' => [
                'required',
            ],
            'status' => [
                'required'
            ],
            'exchange_rate' => [
                'nullable'
            ],
            'frequency' => [
                'required'
            ],
            'limit_by' => [
                'required'
            ],
            'limit_count' => [
                'required_if:limit_by,COUNT',
            ],
            'limit_date' => [
                'required_if:limit_by,DATE',
            ],
            'items' => [
                'required',
                'array',
            ],
            'items.*' => [
                'required',
            ],
            'items.*.item_id' => [
                'nullable',
                Rule::exists('items', 'id')
                    ->where('company_id', $this->header('company')),
            ]
        ];

        $customer = Customer::whereCompany($this->header('company'))->find($this->customer_id);

        if ($customer && $companyCurrency) {
            if ((string)$customer->currency_id !== $companyCurrency) {
                $rules['exchange_rate'] = [
                    'required',
                ];
            };
        }

        return  $rules;
    }

    public function getRecurringInvoicePayload(): array
    {
        $company_currency = CompanySetting::getSetting('currency', $this->header('company'));
        $current_currency = $this->currency_id;
        $currency = Customer::whereCompany($this->header('company'))->find($this->customer_id)?->currency_id ?? $current_currency;
        $exchange_rate = (string) $company_currency !== (string) $currency ? ($this->exchange_rate ?? 1) : 1;

        $nextInvoiceAt = RecurringInvoice::getNextInvoiceDate($this->frequency, $this->starts_at);

        $allowed = [
            'starts_at',
            'send_automatically',
            'customer_id',
            'status',
            'frequency',
            'limit_by',
            'limit_count',
            'limit_date',
            'notes',
            'discount_type',
            'discount',
            'discount_val',
            'sub_total',
            'total',
            'tax',
            'template_name',
            'sales_tax_type',
            'sales_tax_address_type',
        ];

        return collect($this->only($allowed))
            ->merge([
                'creator_id' => $this->user()->id,
                'company_id' => $this->header('company'),
                'next_invoice_at' => $nextInvoiceAt,
                'tax_per_item' => CompanySetting::getSetting('tax_per_item', $this->header('company')) ?? 'NO ',
                'discount_per_item' => CompanySetting::getSetting('discount_per_item', $this->header('company')) ?? 'NO',
                'due_amount' => $this->total,
                'exchange_rate' => $exchange_rate,
                'currency_id' => $currency
            ])
            ->toArray();
    }
}
