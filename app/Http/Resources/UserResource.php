<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class UserResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'email' => $this->email,
            'phone' => $this->phone,
            'role' => $this->role,
            'contact_name' => $this->contact_name,
            'company_name' => $this->company_name,
            'website' => $this->website,
            'enable_portal' => $this->enable_portal,
            'currency_id' => $this->currency_id,
            'facebook_id' => $this->facebook_id,
            'google_id' => $this->google_id,
            'github_id' => $this->github_id,
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
            'avatar' => $this->avatar,
            'is_owner' => $this->isOwnerForCompany($request->header('company')),
            'is_super_admin' => $this->isSuperAdmin(),
            'roles' => $this->when(
                $request->bearerToken() === null,
                fn () => $this->roles
            ),
            'formatted_created_at' => $this->formatCreatedAt($request->header('company')),
            'currency' => $this->when($this->relationLoaded('currency') && $this->currency !== null, function () {
                return new CurrencyResource($this->currency);
            }),
            'companies' => $this->when($this->relationLoaded('companies') && $this->companies !== null, function () {
                return CompanyResource::collection($this->companies);
            }),
        ];
    }
}
