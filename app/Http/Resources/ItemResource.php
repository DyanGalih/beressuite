<?php

namespace App\Http\Resources;

use Illuminate\Http\Resources\Json\JsonResource;

class ItemResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     */
    public function toArray($request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'description' => $this->description,
            'price' => $this->price,
            'unit_id' => $this->unit_id,
            'company_id' => $this->company_id,
            'creator_id' => $this->creator_id,
            'currency_id' => $this->currency_id,
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
            'tax_per_item' => $this->tax_per_item,
            'formatted_created_at' => $this->formattedCreatedAt,
            'unit' => $this->when($this->relationLoaded('unit') && $this->unit, function () {
                return new UnitResource($this->unit);
            }),
            'company' => $this->when($this->relationLoaded('company') && $this->company, function () {
                return new CompanyResource($this->company);
            }),
            'taxes' => $this->when($this->relationLoaded('taxes') && $this->taxes->isNotEmpty(), function () {
                return TaxResource::collection($this->taxes);
            }),
            'currency' => $this->when($this->relationLoaded('currency') && $this->currency, function () {
                return new CurrencyResource($this->currency);
            }),
        ];
    }
}
