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
use Illuminate\Http\JsonResponse;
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
    public function __invoke(BulkExchangeRateRequest $request): JsonResponse
    {
        abort_unless(
            BouncerFacade::can('edit-exchange-rate-provider', ExchangeRateProvider::class),
            403
        );

        $companyId = $request->header('company');
        $bulkExchangeRate = CompanySetting::getSetting('bulk_exchange_rate_configured', $companyId);

        if ($bulkExchangeRate == 'NO') {
            return DB::transaction(function () use ($request, $companyId) {
                if ($request->currencies) {
                    foreach ($request->currencies as $currency) {
                        $exchangeRate = $currency['exchange_rate'] ?? 1;

                        $invoices = Invoice::whereCompany($companyId)
                            ->where('currency_id', $currency['id'])
                            ->with(['items.taxes', 'taxes'])
                            ->get();

                        if ($invoices) {
                            foreach ($invoices as $invoice) {
                                $invoice->update([
                                    'exchange_rate' => $exchangeRate,
                                    'base_discount_val' => $invoice->discount_val * $exchangeRate,
                                    'base_sub_total' => $invoice->sub_total * $exchangeRate,
                                    'base_total' => $invoice->total * $exchangeRate,
                                    'base_tax' => $invoice->tax * $exchangeRate,
                                    'base_due_amount' => $invoice->due_amount * $exchangeRate,
                                ]);

                                $this->items($invoice);
                            }
                        }

                        $estimates = Estimate::whereCompany($companyId)
                            ->where('currency_id', $currency['id'])
                            ->with(['items.taxes', 'taxes'])
                            ->get();

                        if ($estimates) {
                            foreach ($estimates as $estimate) {
                                $estimate->update([
                                    'exchange_rate' => $exchangeRate,
                                    'base_discount_val' => $estimate->discount_val * $exchangeRate,
                                    'base_sub_total' => $estimate->sub_total * $exchangeRate,
                                    'base_total' => $estimate->total * $exchangeRate,
                                    'base_tax' => $estimate->tax * $exchangeRate,
                                ]);

                                $this->items($estimate);
                            }
                        }

                        $taxes = Tax::whereCompany($companyId)
                            ->where('currency_id', $currency['id'])
                            ->get();

                        if ($taxes) {
                            foreach ($taxes as $tax) {
                                $tax->exchange_rate = $exchangeRate;
                                $tax->base_amount = $tax->amount * $exchangeRate;
                                $tax->save();
                            }
                        }

                        $payments = Payment::whereCompany($companyId)
                            ->where('currency_id', $currency['id'])
                            ->get();

                        if ($payments) {
                            foreach ($payments as $payment) {
                                $payment->exchange_rate = $exchangeRate;
                                $payment->base_amount = $payment->amount * $exchangeRate;
                                $payment->save();
                            }
                        }
                    }
                }

                $settings = [
                    'bulk_exchange_rate_configured' => 'YES',
                ];

                CompanySetting::setSettings($settings, $companyId);

                return response()->json([
                    'success' => true,
                ]);
            });
        }

        return response()->json([
            'error' => false,
        ]);
    }

    public function items($model): void
    {
        $model->loadMissing(['items.taxes', 'taxes']);

        foreach ($model->items as $item) {
            $item->update([
                'exchange_rate' => $model->exchange_rate,
                'base_discount_val' => $item->discount_val * $model->exchange_rate,
                'base_price' => $item->price * $model->exchange_rate,
                'base_tax' => $item->tax * $model->exchange_rate,
                'base_total' => $item->total * $model->exchange_rate,
            ]);

            $this->taxes($item);
        }

        $this->taxes($model);
    }

    public function taxes($model): void
    {
        $model->loadMissing('taxes');

        if ($model->relationLoaded('taxes') && $model->taxes->isNotEmpty()) {
            foreach ($model->taxes as $tax) {
                $tax->update([
                    'exchange_rate' => $model->exchange_rate,
                    'base_amount' => $tax->amount * $model->exchange_rate,
                ]);
            }
        }
    }
}
