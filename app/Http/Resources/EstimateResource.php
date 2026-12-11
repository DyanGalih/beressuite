<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class EstimateResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'estimate_date' => $this->estimate_date instanceof \DateTimeInterface ? $this->estimate_date->format('Y-m-d') : $this->estimate_date,
            'expiry_date' => $this->expiry_date instanceof \DateTimeInterface ? $this->expiry_date->format('Y-m-d') : $this->expiry_date,
            'estimate_number' => $this->estimate_number,
            'status' => $this->status,
            'reference_number' => $this->reference_number,
            'tax_per_item' => $this->tax_per_item,
            'discount_per_item' => $this->discount_per_item,
            'notes' => $this->getNotes(),
            'discount' => $this->discount,
            'discount_type' => $this->discount_type,
            'discount_val' => $this->discount_val,
            'sub_total' => $this->sub_total,
            'total' => $this->total,
            'tax' => $this->tax,
            'unique_hash' => $this->unique_hash,
            'creator_id' => $this->creator_id,
            'template_name' => $this->template_name,
            'customer_id' => $this->customer_id,
            'exchange_rate' => $this->exchange_rate,
            'base_discount_val' => $this->base_discount_val,
            'base_sub_total' => $this->base_sub_total,
            'base_total' => $this->base_total,
            'base_tax' => $this->base_tax,
            'sequence_number' => $this->sequence_number,
            'currency_id' => $this->currency_id,
            'updated_at' => $this->updated_at,
            'formatted_expiry_date' => $this->formattedExpiryDate,
            'formatted_estimate_date' => $this->formattedEstimateDate,
            'estimate_pdf_url' => $this->estimatePdfUrl,
            'sales_tax_type' => $this->sales_tax_type,
            'sales_tax_address_type' => $this->sales_tax_address_type,
            'items' => $this->when($this->relationLoaded('items') && $this->items->isNotEmpty(), function () {
                return EstimateItemResource::collection($this->items);
            }),
            'customer' => $this->when($this->relationLoaded('customer') && $this->customer, function () {
                return new CustomerResource($this->customer);
            }),
            'creator' => $this->when($this->relationLoaded('creator') && $this->creator, function () {
                return new UserResource($this->creator);
            }),
            'taxes' => $this->when($this->relationLoaded('taxes') && $this->taxes->isNotEmpty(), function () {
                return TaxResource::collection($this->taxes);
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
        ];
    }
}
