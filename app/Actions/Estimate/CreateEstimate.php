<?php

namespace App\Actions\Estimate;

use App\Actions\Action;
use App\Models\CompanySetting;
use App\Models\Estimate;
use App\Models\ExchangeRateLog;
use App\Services\SerialNumberFormatter;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Vinkla\Hashids\Facades\Hashids;

class CreateEstimate implements Action
{
    public function __invoke(
        array $data,
        array $items = [],
        array $taxes = [],
        iterable|object|null $customFields = null
    ): Estimate {
        $items = $data['items'] ?? $items;
        $taxes = $data['taxes'] ?? $taxes;
        $customFields ??= $data['customFields'] ?? null;

        return DB::transaction(function () use ($data, $items, $taxes, $customFields): Estimate {
            $estimate = Estimate::create(Arr::except($data, [
                'items',
                'taxes',
                'customFields',
                'estimateSend',
                'subject',
                'body',
            ]));
            $estimate->unique_hash = Hashids::connection(Estimate::class)->encode($estimate->id);

            $serial = (new SerialNumberFormatter())
                ->setModel($estimate)
                ->setCompany($estimate->company_id)
                ->setCustomer($estimate->customer_id)
                ->setNextNumbers();

            $estimate->sequence_number = $serial->nextSequenceNumber;
            $estimate->customer_sequence_number = $serial->nextCustomerSequenceNumber;
            $estimate->save();

            if ((string) $estimate->currency_id !== (string) CompanySetting::getSetting('currency', $estimate->company_id)) {
                ExchangeRateLog::addExchangeRateLog($estimate);
            }

            self::createItems($estimate, $items);
            self::createTaxes($estimate, $taxes);

            if ($customFields) {
                $estimate->addCustomFields($customFields);
            }

            return Estimate::with([
                'items.taxes',
                'items.fields',
                'items.fields.customField',
                'customer',
                'taxes',
            ])->findOrFail($estimate->id);
        });
    }

    public static function createItems(
        Estimate $estimate,
        iterable $estimateItems,
        float|int|null $exchangeRate = null
    ): void {
        $exchangeRate = (float) ($exchangeRate ?? $estimate->exchange_rate ?? 1);

        foreach ($estimateItems as $estimateItem) {
            $estimateItem = (array) $estimateItem;
            $taxes = $estimateItem['taxes'] ?? [];
            $customFields = $estimateItem['custom_fields'] ?? [];

            $attributes = Arr::except($estimateItem, [
                'id',
                'invoice_id',
                'estimate_id',
                'recurring_invoice_id',
                'taxes',
                'custom_fields',
            ]);
            $attributes['company_id'] = $estimate->company_id;
            $attributes['exchange_rate'] = $exchangeRate;
            $attributes['base_price'] = ($attributes['price'] ?? 0) * $exchangeRate;
            $attributes['base_discount_val'] = ($attributes['discount_val'] ?? 0) * $exchangeRate;
            $attributes['base_tax'] = ($attributes['tax'] ?? 0) * $exchangeRate;
            $attributes['base_total'] = ($attributes['total'] ?? 0) * $exchangeRate;

            $item = $estimate->items()->create($attributes);

            foreach ($taxes as $tax) {
                $tax = (array) $tax;
                if (($tax['amount'] ?? null) === null) {
                    continue;
                }

                $tax = Arr::except($tax, [
                    'id',
                    'invoice_id',
                    'estimate_id',
                    'invoice_item_id',
                    'estimate_item_id',
                    'recurring_invoice_id',
                ]);
                $tax['company_id'] = $estimate->company_id;
                $tax['exchange_rate'] = $exchangeRate;
                $tax['base_amount'] = $tax['amount'] * $exchangeRate;
                $tax['currency_id'] = $estimate->currency_id;
                $item->taxes()->create($tax);
            }

            if ($customFields) {
                $item->addCustomFields($customFields);
            }
        }
    }

    public static function createTaxes(
        Estimate $estimate,
        iterable $taxes,
        float|int|null $exchangeRate = null
    ): void {
        $exchangeRate = (float) ($exchangeRate ?? $estimate->exchange_rate ?? 1);

        foreach ($taxes as $tax) {
            $tax = (array) $tax;
            if (($tax['amount'] ?? null) === null) {
                continue;
            }

            $attributes = Arr::except($tax, [
                'id',
                'invoice_id',
                'estimate_id',
                'invoice_item_id',
                'estimate_item_id',
                'recurring_invoice_id',
            ]);
            $attributes['company_id'] = $estimate->company_id;
            $attributes['exchange_rate'] = $exchangeRate;
            $attributes['base_amount'] = $attributes['amount'] * $exchangeRate;
            $attributes['currency_id'] = $estimate->currency_id;
            $estimate->taxes()->create($attributes);
        }
    }
}
