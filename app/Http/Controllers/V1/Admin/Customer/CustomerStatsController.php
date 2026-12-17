<?php

namespace App\Http\Controllers\V1\Admin\Customer;

use App\Http\Controllers\Controller;
use App\Http\Resources\CustomerResource;
use App\Models\CompanySetting;
use App\Models\Customer;
use App\Models\Expense;
use App\Models\Invoice;
use App\Models\Payment;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class CustomerStatsController extends Controller
{
    /**
     * Handle the incoming request.
     */
    public function __invoke(Request $request, Customer $customer): CustomerResource
    {
        $this->authorize('view', $customer);

        $fiscalYear = CompanySetting::getSetting('fiscal_year', $request->header('company'));
        $startDate = Carbon::now();
        $terms = explode('-', $fiscalYear);
        $fiscalYearStartMonth = (int) $terms[0];

        if ($fiscalYearStartMonth <= $startDate->month) {
            $startDate->month($fiscalYearStartMonth)->startOfMonth();
        } else {
            $startDate->subYear()->month($fiscalYearStartMonth)->startOfMonth();
        }

        if ($request->has('previous_year')) {
            $startDate->subYear()->startOfMonth();
        }

        $rangeStart = $startDate->copy()->startOfMonth();
        $rangeEnd = $rangeStart->copy()->addMonths(11)->endOfMonth();

        $monthKeys = [];
        $months = [];
        $cursor = $rangeStart->copy();

        for ($monthCounter = 0; $monthCounter < 12; $monthCounter++) {
            $monthKeys[] = $cursor->format('Y-m');
            $months[] = $cursor->format('M');
            $cursor->addMonth();
        }

        $monthExpression = match (DB::connection()->getDriverName()) {
            'sqlite' => "strftime('%Y-%m', %s)",
            'pgsql' => "to_char(%s, 'YYYY-MM')",
            default => "DATE_FORMAT(%s, '%Y-%m')",
        };

        $invoiceByMonth = Invoice::whereBetween('invoice_date', [$rangeStart, $rangeEnd])
            ->whereCompany($request->header('company'))
            ->whereCustomer($customer->id)
            ->selectRaw(str_replace('%s', 'invoice_date', $monthExpression).' as month, SUM(total) as total')
            ->groupBy('month')
            ->pluck('total', 'month');

        $expenseByMonth = Expense::whereBetween('expense_date', [$rangeStart, $rangeEnd])
            ->whereCompany($request->header('company'))
            ->whereUser($customer->id)
            ->selectRaw(str_replace('%s', 'expense_date', $monthExpression).' as month, SUM(amount) as total')
            ->groupBy('month')
            ->pluck('total', 'month');

        $receiptByMonth = Payment::whereBetween('payment_date', [$rangeStart, $rangeEnd])
            ->whereCompany($request->header('company'))
            ->whereCustomer($customer->id)
            ->selectRaw(str_replace('%s', 'payment_date', $monthExpression).' as month, SUM(amount) as total')
            ->groupBy('month')
            ->pluck('total', 'month');

        $invoiceTotals = array_map(static fn (string $key): float => (float) ($invoiceByMonth[$key] ?? 0), $monthKeys);
        $expenseTotals = array_map(static fn (string $key): float => (float) ($expenseByMonth[$key] ?? 0), $monthKeys);
        $receiptTotals = array_map(static fn (string $key): float => (float) ($receiptByMonth[$key] ?? 0), $monthKeys);

        $netProfits = [];
        foreach ($receiptTotals as $index => $receiptTotal) {
            $netProfits[] = $receiptTotal - $expenseTotals[$index];
        }

        $salesTotal = array_sum($invoiceTotals);
        $totalReceipts = array_sum($receiptTotals);
        $totalExpenses = array_sum($expenseTotals);
        $netProfit = (int) $totalReceipts - (int) $totalExpenses;

        $chartData = [
            'months' => $months,
            'invoiceTotals' => $invoiceTotals,
            'expenseTotals' => $expenseTotals,
            'receiptTotals' => $receiptTotals,
            'netProfit' => $netProfit,
            'netProfits' => $netProfits,
            'salesTotal' => $salesTotal,
            'totalReceipts' => $totalReceipts,
            'totalExpenses' => $totalExpenses,
        ];

        $customer->load(['billingAddress.country', 'shippingAddress.country', 'fields.customField', 'fields.company', 'company', 'currency']);

        return (new CustomerResource($customer))
            ->additional(['meta' => [
                'chartData' => $chartData
            ]]);
    }
}
