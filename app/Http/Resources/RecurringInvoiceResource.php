<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class RecurringInvoiceResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'starts_at' => $this->starts_at instanceof \DateTimeInterface ? $this->starts_at->format('Y-m-d') : $this->starts_at,
            'formatted_starts_at' => $this->formattedStartsAt,
            'formatted_created_at' => $this->formattedCreatedAt,
            'formatted_next_invoice_at' => $this->formattedNextInvoiceAt,
            'formatted_limit_date' => $this->formattedLimitDate,
            'send_automatically' => $this->send_automatically,
            'customer_id' => $this->customer_id,
            'company_id' => $this->company_id,
            'creator_id' => $this->creator_id,
            'status' => $this->status,
            'next_invoice_at' => $this->next_invoice_at instanceof \DateTimeInterface ? $this->next_invoice_at->format('Y-m-d') : $this->next_invoice_at,
            'frequency' => $this->frequency,
            'limit_by' => $this->limit_by,
            'limit_count' => $this->limit_count,
            'limit_date' => $this->limit_date instanceof \DateTimeInterface ? $this->limit_date->format('Y-m-d') : $this->limit_date,
            'exchange_rate' => $this->exchange_rate,
            'tax_per_item' => $this->tax_per_item,
            'discount_per_item' => $this->discount_per_item,
            'notes' => $this->notes,
            'discount_type' => $this->discount_type,
            'discount' => $this->discount,
            'discount_val' => $this->discount_val,
            'sub_total' => $this->sub_total,
            'total' => $this->total,
            'tax' => $this->tax,
            'due_amount' => $this->due_amount,
            'template_name' => $this->template_name,
            'sales_tax_type' => $this->sales_tax_type,
            'sales_tax_address_type' => $this->sales_tax_address_type,
            'updated_at' => $this->updated_at,
            'fields' => $this->when($this->relationLoaded('fields'), function () {
                return CustomFieldValueResource::collection($this->fields);
            }),
            'items' => $this->when($this->relationLoaded('items'), function () {
                return InvoiceItemResource::collection($this->items);
            }),
            'customer' => $this->when($this->relationLoaded('customer') && $this->customer !== null, function () {
                return new CustomerResource($this->customer);
            }),
            'company' => $this->when($this->relationLoaded('company') && $this->company !== null, function () {
                return new CompanyResource($this->company);
            }),
            'invoices' => $this->when($this->relationLoaded('invoices'), function () {
                return InvoiceResource::collection($this->invoices);
            }),
            'taxes' => $this->when($this->relationLoaded('taxes'), function () {
                return TaxResource::collection($this->taxes);
            }),
            'creator' => $this->when($this->relationLoaded('creator') && $this->creator !== null, function () {
                return new UserResource($this->creator);
            }),
            'currency' => $this->when($this->relationLoaded('currency') && $this->currency !== null, function () {
                return new CurrencyResource($this->currency);
            }),
        ];
    }
}
