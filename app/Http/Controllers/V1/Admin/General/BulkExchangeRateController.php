<?php

namespace App\Http\Controllers\V1\Admin\General;

use App\Http\Controllers\Controller;
use App\Http\Requests\BulkExchangeRateRequest;
use App\Models\CompanySetting;
use App\Models\Estimate;
use App\Models\ExchangeRateProvider;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\Tax;
use Illuminate\Support\Facades\DB;
use Silber\Bouncer\BouncerFacade;

class BulkExchangeRateController extends Controller
{
    /**
     * Handle the incoming request.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return \Illuminate\Http\Response
     */
    public function __invoke(BulkExchangeRateRequest $request)
    {
        abort_unless(
            BouncerFacade::can('edit-exchange-rate-provider', ExchangeRateProvider::class),
            403
        );

        $companyId = $request->header('company');
        $bulkExchangeRate = CompanySetting::getSetting('bulk_exchange_rate_configured', $companyId);

        if ($bulkExchangeRate == 'NO') {
            DB::transaction(function () use ($request, $companyId) {
                foreach ($request->currencies as $currency) {
                    $currency['exchange_rate'] = $currency['exchange_rate'] ?? 1;

                    $invoices = Invoice::whereCompany($companyId)
                        ->where('currency_id', $currency['id'])
                        ->get();

                    foreach ($invoices as $invoice) {
                        $invoice->update([
                            'exchange_rate' => $currency['exchange_rate'],
                            'base_discount_val' => $invoice->sub_total * $currency['exchange_rate'],
                            'base_sub_total' => $invoice->sub_total * $currency['exchange_rate'],
                            'base_total' => $invoice->total * $currency['exchange_rate'],
                            'base_tax' => $invoice->tax * $currency['exchange_rate'],
                            'base_due_amount' => $invoice->due_amount * $currency['exchange_rate']
                        ]);

                        $this->items($invoice, $companyId);
                    }

                    $estimates = Estimate::whereCompany($companyId)
                        ->where('currency_id', $currency['id'])
                        ->get();

                    foreach ($estimates as $estimate) {
                        $estimate->update([
                            'exchange_rate' => $currency['exchange_rate'],
                            'base_discount_val' => $estimate->sub_total * $currency['exchange_rate'],
                            'base_sub_total' => $estimate->sub_total * $currency['exchange_rate'],
                            'base_total' => $estimate->total * $currency['exchange_rate'],
                            'base_tax' => $estimate->tax * $currency['exchange_rate']
                        ]);

                        $this->items($estimate, $companyId);
                    }

                    $taxes = Tax::whereCompany($companyId)
                        ->where('currency_id', $currency['id'])
                        ->get();

                    foreach ($taxes as $tax) {
                        $tax->base_amount = $tax->base_amount * $currency['exchange_rate'];
                        $tax->save();
                    }

                    $payments = Payment::whereCompany($companyId)
                        ->where('currency_id', $currency['id'])
                        ->get();

                    foreach ($payments as $payment) {
                        $payment->exchange_rate = $currency['exchange_rate'];
                        $payment->base_amount = $payment->amount * $currency['exchange_rate'];
                        $payment->save();
                    }
                }
            });

            $settings = [
                'bulk_exchange_rate_configured' => 'YES'
            ];

            CompanySetting::setSettings($settings, $companyId);

            return response()->json([
                'success' => true
            ]);
        }

        return response()->json([
            'error' => false
        ]);
    }

    public function items($model, int|string $companyId): void
    {
        foreach ($model->items()->where('company_id', $companyId)->get() as $item) {
            $item->update([
                'exchange_rate' => $model->exchange_rate,
                'base_discount_val' => $item->discount_val * $model->exchange_rate,
                'base_price' => $item->price * $model->exchange_rate,
                'base_tax' => $item->tax * $model->exchange_rate,
                'base_total' => $item->total * $model->exchange_rate
            ]);

            $this->taxes($item, $companyId);
        }

        $this->taxes($model, $companyId);
    }

    public function taxes($model, int|string $companyId): void
    {
        foreach ($model->taxes()->where('company_id', $companyId)->get() as $tax) {
            $tax->update([
                'exchange_rate' => $model->exchange_rate,
                'base_amount' => $tax->amount * $model->exchange_rate,
            ]);
        }
    }
}
