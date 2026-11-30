<?php

namespace App\Http\Controllers\V1\Customer\Estimate;

use App\Http\Controllers\Controller;
use App\Http\Resources\Customer\EstimateResource;
use App\Models\Company;
use App\Models\Estimate;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Auth;

class EstimatesController extends Controller
{
    public function index(Request $request, Company $company): AnonymousResourceCollection
    {
        $requestedLimit = $request->input('limit', 10);
        $limit = is_numeric($requestedLimit)
            ? min(max((int) $requestedLimit, 1), 10)
            : 10;

        $estimates = Estimate::whereCompany($company->id)
            ->with([
                'items' => fn ($query) => $query->where('estimate_items.company_id', $company->id),
                'customer' => fn ($query) => $query->where('customers.company_id', $company->id),
                'taxes' => fn ($query) => $query->where('taxes.company_id', $company->id),
                'creator',
            ])
            ->where('status', '<>', 'DRAFT')
            ->whereCustomer(Auth::guard('customer')->id())
            ->applyFilters($request->only([
                'status',
                'estimate_number',
                'from_date',
                'to_date',
                'orderByField',
                'orderBy',
            ]))
            ->latest()
            ->paginateData($limit);

        return (EstimateResource::collection($estimates))
            ->additional(['meta' => [
                'estimateTotalCount' => Estimate::whereCompany($company->id)->where('status', '<>', 'DRAFT')->whereCustomer(Auth::guard('customer')->id())->count(),
        ]]);
    }

    public function show(Company $company, int|string $id): EstimateResource|JsonResponse
    {
        $estimate = $company->estimates()
            ->whereCustomer(Auth::guard('customer')->id())
            ->where('id', $id)
            ->first();

        if (! $estimate) {
            return response()->json(['error' => 'estimate_not_found'], 404);
        }

        return new EstimateResource($estimate);
    }
}
