<?php

namespace App\Http\Resources;

use Illuminate\Http\Resources\Json\JsonResource;

class ExchangeRateProviderResource extends JsonResource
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
            'key_configured' => ! empty($this->key),
            'driver' => $this->driver,
            'currencies' => $this->currencies,
            'driver_config' => $this->driver_config,
            'company_id' => $this->company_id,
            'active' => $this->active,
            'company' => $this->when($this->relationLoaded('company') && $this->company !== null, function () {
                return new CompanyResource($this->company);
            }),
        ];
    }
}
