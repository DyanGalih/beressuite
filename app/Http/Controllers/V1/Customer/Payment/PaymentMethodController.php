<?php

namespace App\Http\Controllers\V1\Customer\Payment;

use App\Http\Controllers\Controller;
use App\Http\Resources\Customer\PaymentMethodResource;
use App\Models\Company;
use App\Models\PaymentMethod;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class PaymentMethodController extends Controller
{
    public function __invoke(Request $request, Company $company): AnonymousResourceCollection
    {
        $search = trim((string) $request->input('search', ''));

        return PaymentMethodResource::collection(
            PaymentMethod::where('company_id', $company->id)
                ->when($search !== '', function ($query) use ($search) {
                    return $query->where('name', 'like', "%{$search}%");
                })
                ->with('company')
                ->paginateData($request->input('limit', 10))
        );
    }
}
