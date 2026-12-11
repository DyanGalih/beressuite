<?php

namespace App\Http\Controllers\V1\Admin\General;

use App\Http\Controllers\Controller;
use App\Models\Currency;
use App\Models\Estimate;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\Tax;
use Illuminate\Http\Request;

class GetAllUsedCurrenciesController extends Controller
{
    /**
     * Handle the incoming request.
     *
     * @return \Illuminate\Http\Response
     */
    public function __invoke(Request $request): \Illuminate\Http\JsonResponse
    {
        $this->authorize('viewAny', Invoice::class);
        $companyId = $request->header('company');

        $invoices = Invoice::whereCompany($companyId)->whereNull('exchange_rate')->pluck('currency_id')->toArray();

        $taxes = Tax::whereCompany($companyId)->whereNull('exchange_rate')->pluck('currency_id')->toArray();

        $estimates = Estimate::whereCompany($companyId)->whereNull('exchange_rate')->pluck('currency_id')->toArray();

        $payments = Payment::whereCompany($companyId)->whereNull('exchange_rate')->pluck('currency_id')->toArray();

        $currencies = array_merge($invoices, $taxes, $estimates, $payments);
        $limit = max(1, min((int) $request->input('limit', 100), 100));
        $paginator = Currency::whereIn('id', $currencies)
            ->orderBy('id')
            ->paginate($limit);

        return response()->json([
            'currencies' => $paginator->items(),
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
            ],
        ]);
    }
}
