<?php

namespace App\Http\Controllers\V1\Customer\General;

use App\Http\Controllers\Controller;
use App\Http\Requests\Customer\CustomerProfileRequest;
use App\Http\Resources\Customer\CustomerResource;
use App\Models\Company;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class ProfileController extends Controller
{
    public function updateProfile(Company $company, CustomerProfileRequest $request): CustomerResource
    {
        $customer = Auth::guard('customer')->user();
        abort_unless((int) $customer->company_id === (int) $company->id, 403);

        $customer->update($request->validated());

        if (isset($request->is_customer_avatar_removed) && (bool) $request->is_customer_avatar_removed) {
            $customer->clearMediaCollection('customer_avatar');
        }
        if ($customer && $request->hasFile('customer_avatar')) {
            $customer->clearMediaCollection('customer_avatar');

            $customer->addMediaFromRequest('customer_avatar')
            ->toMediaCollection('customer_avatar');
        }

        if ($request->billing !== null) {
            $customer->billingAddress()->delete();
            $customer->addresses()->create($request->getBillingAddress());
        }

        if ($request->shipping !== null) {
            $customer->shippingAddress()->delete();
            $customer->addresses()->create($request->getShippingAddress());
        }

        $customer->flushDetailCachesAfterCommit($company->id);

        $customer->load(['billingAddress.country', 'shippingAddress.country', 'fields.customField', 'fields.company', 'company.address.country', 'currency']);

        return new CustomerResource($customer);
    }

    public function getUser(Request $request, Company $company): CustomerResource
    {
        $customer = Auth::guard('customer')->user();
        abort_unless((int) $customer->company_id === (int) $company->id, 403);

        $customer?->load(['billingAddress.country', 'shippingAddress.country', 'fields.customField', 'fields.company', 'company.address.country', 'currency']);

        return new CustomerResource($customer);
    }
}
