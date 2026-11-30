<?php

namespace App\Http\Controllers\V1\Customer\Payment;

use App\Http\Controllers\Controller;
use App\Http\Resources\Customer\PaymentResource;
use App\Models\Company;
use App\Models\Payment;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Auth;

class PaymentsController extends Controller
{
    public function index(Request $request, Company $company): AnonymousResourceCollection
    {
        $requestedLimit = $request->input('limit', 10);
        $limit = is_numeric($requestedLimit)
            ? min(max((int) $requestedLimit, 1), 10)
            : 10;

        $payments = Payment::whereCompany($company->id)
            ->with([
                'customer' => fn ($query) => $query->where('customers.company_id', $company->id),
                'invoice' => fn ($query) => $query->where('invoices.company_id', $company->id),
                'paymentMethod' => fn ($query) => $query->where('payment_methods.company_id', $company->id),
                'creator',
            ])
            ->whereCustomer(Auth::guard('customer')->id())
            ->leftJoin('invoices', function ($join) use ($company) {
                $join->on('invoices.id', '=', 'payments.invoice_id')
                    ->where('invoices.company_id', $company->id);
            })
            ->applyFilters($request->only([
                'payment_number',
                'payment_method_id',
                'orderByField',
                'orderBy',
            ]))
            ->select('payments.*', 'invoices.invoice_number')
            ->latest()
            ->paginateData($limit);

        return (PaymentResource::collection($payments))
            ->additional(['meta' => [
                'paymentTotalCount' => Payment::whereCompany($company->id)->whereCustomer(Auth::guard('customer')->id())->count(),
            ]]);
    }

    public function show(Company $company, int|string $id): PaymentResource|JsonResponse
    {
        $payment = $company->payments()
            ->whereCustomer(Auth::guard('customer')->id())
            ->where('id', $id)
            ->first();

        if (! $payment) {
            return response()->json(['error' => 'payment_not_found'], 404);
        }

        return new PaymentResource($payment);
    }
}
