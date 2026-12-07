<?php

namespace App\Http\Resources;

use Illuminate\Http\Resources\Json\JsonResource;

class ExpenseResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return array
     */
    public function toArray($request)
    {
        return [
            'id' => $this->id,
            'expense_date' => $this->expense_date instanceof \DateTimeInterface ? $this->expense_date->format('Y-m-d') : $this->expense_date,
            'amount' => $this->amount,
            'notes' => $this->notes,
            'customer_id' => $this->customer_id,
            'attachment_receipt_url' => $this->receipt_url,
            'attachment_receipt' => $this->receipt,
            'attachment_receipt_meta' => $this->receipt_meta,
            'company_id' => $this->company_id,
            'expense_category_id' => $this->expense_category_id,
            'creator_id' => $this->creator_id,
            'formatted_expense_date' => $this->formattedExpenseDate,
            'formatted_created_at' => $this->formattedCreatedAt,
            'exchange_rate' => $this->exchange_rate,
            'currency_id' => $this->currency_id,
            'base_amount' => $this->base_amount,
            'payment_method_id' => $this->payment_method_id,
            'updated_at' => $this->updated_at,
            'customer' => $this->when($this->relationLoaded('customer') && $this->customer, function () {
                return new CustomerResource($this->customer);
            }),
            'expense_category' => $this->when($this->relationLoaded('category') && $this->category, function () {
                return new ExpenseCategoryResource($this->category);
            }),
            'creator' => $this->when($this->relationLoaded('creator') && $this->creator, function () {
                return new UserResource($this->creator);
            }),
            'fields' => $this->when($this->relationLoaded('fields') && $this->fields->isNotEmpty(), function () {
                return CustomFieldValueResource::collection($this->fields);
            }),
            'company' => $this->when($this->relationLoaded('company') && $this->company, function () {
                return new CompanyResource($this->company);
            }),
            'currency' => $this->when($this->relationLoaded('currency') && $this->currency, function () {
                return new CurrencyResource($this->currency);
            }),
            'payment_method' => $this->when($this->relationLoaded('paymentMethod') && $this->paymentMethod, function () {
                return new PaymentMethodResource($this->paymentMethod);
            }),
        ];
    }
}
