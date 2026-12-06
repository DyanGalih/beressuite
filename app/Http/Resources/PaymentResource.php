<?php

namespace App\Http\Resources;

use Illuminate\Http\Resources\Json\JsonResource;

class PaymentResource extends JsonResource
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
            'payment_number' => $this->payment_number,
            'payment_date' => $this->payment_date instanceof \DateTimeInterface ? $this->payment_date->format('Y-m-d') : $this->payment_date,
            'notes' => $this->getNotes(),
            'amount' => $this->amount,
            'unique_hash' => $this->unique_hash,
            'invoice_id' => $this->invoice_id,
            'company_id' => $this->company_id,
            'payment_method_id' => $this->payment_method_id,
            'creator_id' => $this->creator_id,
            'customer_id' => $this->customer_id,
            'exchange_rate' => $this->exchange_rate,
            'base_amount' => $this->base_amount,
            'currency_id' => $this->currency_id,
            'transaction_id' => $this->transaction_id,
            'sequence_number' => $this->sequence_number,
            'updated_at' => $this->updated_at,
            'formatted_created_at' => $this->formattedCreatedAt,
            'formatted_payment_date' => $this->formattedPaymentDate,
            'payment_pdf_url' => $this->paymentPdfUrl,
            'customer' => $this->when($this->relationLoaded('customer') && $this->customer !== null, function () {
                return new CustomerResource($this->customer);
            }),
            'invoice' => $this->when($this->relationLoaded('invoice') && $this->invoice !== null, function () {
                return new InvoiceResource($this->invoice);
            }),
            'payment_method' => $this->when($this->relationLoaded('paymentMethod') && $this->paymentMethod !== null, function () {
                return new PaymentMethodResource($this->paymentMethod);
            }),
            'fields' => $this->when($this->relationLoaded('fields') && $this->fields->isNotEmpty(), function () {
                return CustomFieldValueResource::collection($this->fields);
            }),
            'company' => $this->when($this->relationLoaded('company') && $this->company !== null, function () {
                return new CompanyResource($this->company);
            }),
            'currency' => $this->when($this->relationLoaded('currency') && $this->currency !== null, function () {
                return new CurrencyResource($this->currency);
            }),
            'transaction' => $this->when($this->relationLoaded('transaction') && $this->transaction !== null, function () {
                return new TransactionResource($this->transaction);
            }),
        ];
    }
}
