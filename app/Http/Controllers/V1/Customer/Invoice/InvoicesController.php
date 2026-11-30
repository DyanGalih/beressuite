<?php

namespace App\Http\Controllers\V1\Customer\Invoice;

use App\Http\Controllers\Controller;
use App\Http\Resources\Customer\InvoiceResource;
use App\Models\Company;
use App\Models\Invoice;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Auth;

class InvoicesController extends Controller
{
    public function index(Request $request, Company $company): AnonymousResourceCollection
    {
        $requestedLimit = $request->input('limit', 10);
        $limit = is_numeric($requestedLimit)
            ? min(max((int) $requestedLimit, 1), 10)
            : 10;

        $invoices = Invoice::whereCompany($company->id)
            ->with([
                'items' => fn ($query) => $query->where('invoice_items.company_id', $company->id),
                'customer' => fn ($query) => $query->where('customers.company_id', $company->id),
                'taxes' => fn ($query) => $query->where('taxes.company_id', $company->id),
            ])
            ->where('status', '<>', 'DRAFT')
            ->applyFilters($request->all())
            ->whereCustomer(Auth::guard('customer')->id())
            ->latest()
            ->paginateData($limit);

        return (InvoiceResource::collection($invoices))
            ->additional(['meta' => [
            'invoiceTotalCount' => Invoice::whereCompany($company->id)->where('status', '<>', 'DRAFT')->whereCustomer(Auth::guard('customer')->id())->count(),
        ]]);
    }

    public function show(Company $company, int|string $id): InvoiceResource|JsonResponse
    {
        $invoice = $company->invoices()
            ->whereCustomer(Auth::guard('customer')->id())
            ->where('id', $id)
            ->first();

        if (! $invoice) {
            return response()->json(['error' => 'invoice_not_found'], 404);
        }

        return new InvoiceResource($invoice);
    }
}
