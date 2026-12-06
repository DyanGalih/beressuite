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
    public function index(Request $request): AnonymousResourceCollection
    {
        $limit = $request->has('limit') ? $request->limit : 10;

        $payments = Payment::with([
                'customer.currency',
                'invoice.customer',
                'invoice.company',
                'paymentMethod',
                'creator',
                'company',
                'currency',
                'transaction',
                'fields.customField.company',
                'fields.company',
            ])
            ->whereCustomer(Auth::guard('customer')->id())
            ->leftJoin('invoices', 'invoices.id', '=', 'payments.invoice_id')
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
                'paymentTotalCount' => Payment::whereCustomer(Auth::guard('customer')->id())->count(),
            ]]);
    }

    public function show(Request $request, Company $company, int|string $id): PaymentResource|JsonResponse
    {
        $payment = $company->payments()
            ->whereCustomer(Auth::guard('customer')->id())
            ->where('id', $id)
            ->first();

        if (! $payment) {
            return response()->json(['error' => 'payment_not_found'], 404);
        }

        $payload = Payment::rememberDetailPayload(
            'customer',
            $company->id,
            $payment->id,
            function () use ($payment, $request): array {
                $payment->refresh()->load([
                    'customer.currency',
                    'invoice',
                    'paymentMethod',
                    'company',
                    'currency',
                    'transaction',
                    'fields.customField.company',
                    'fields.company',
                ]);

                return (new PaymentResource($payment))->toResponse($request)->getData(true)['data'];
            }
        );

        return response()->json(['data' => $payload]);
    }
}
