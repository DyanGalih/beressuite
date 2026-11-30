<?php

namespace App\Actions\Invoice;

use App\Actions\Action;
use App\Models\CompanySetting;
use App\Models\ExchangeRateLog;
use App\Models\Invoice;
use App\Services\SerialNumberFormatter;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Vinkla\Hashids\Facades\Hashids;

class CreateInvoice implements Action
{
    public function __invoke(
        array $data,
        array $items = [],
        array $taxes = [],
        iterable|object|null $customFields = null
    ): Invoice {
        $items = $data['items'] ?? $items;
        $taxes = $data['taxes'] ?? $taxes;
        $customFields ??= $data['customFields'] ?? null;

        return DB::transaction(function () use ($data, $items, $taxes, $customFields): Invoice {
            $invoice = Invoice::create(Arr::except($data, [
                'items',
                'taxes',
                'customFields',
                'invoiceSend',
                'subject',
                'body',
            ]));

            $serial = (new SerialNumberFormatter())
                ->setModel($invoice)
                ->setCompany($invoice->company_id)
                ->setCustomer($invoice->customer_id)
                ->setNextNumbers();

            $invoice->sequence_number = $serial->nextSequenceNumber;
            $invoice->customer_sequence_number = $serial->nextCustomerSequenceNumber;
            $invoice->unique_hash = Hashids::connection(Invoice::class)->encode($invoice->id);
            $invoice->save();

            self::createItems($invoice, $items);

            if ((string) $invoice->currency_id !== (string) CompanySetting::getSetting('currency', $invoice->company_id)) {
                ExchangeRateLog::addExchangeRateLog($invoice);
            }

            self::createTaxes($invoice, $taxes);

            if ($customFields) {
                $invoice->addCustomFields($customFields);
            }

            return Invoice::with([
                'items',
                'items.fields',
                'items.fields.customField',
                'customer',
                'taxes',
            ])->findOrFail($invoice->id);
        });
    }

    public static function createItems(Invoice $invoice, iterable $invoiceItems): void
    {
        foreach ($invoiceItems as $invoiceItem) {
            $invoiceItem = (array) $invoiceItem;
            $taxes = $invoiceItem['taxes'] ?? [];
            $customFields = $invoiceItem['custom_fields'] ?? [];
            $exchangeRate = (float) ($invoice->exchange_rate ?? 1);

            $attributes = Arr::except($invoiceItem, [
                'id',
                'invoice_id',
                'estimate_id',
                'recurring_invoice_id',
                'taxes',
                'custom_fields',
            ]);
            $attributes['company_id'] = $invoice->company_id;
            $attributes['exchange_rate'] = $exchangeRate;
            $attributes['base_price'] = ($attributes['price'] ?? 0) * $exchangeRate;
            $attributes['base_discount_val'] = ($attributes['discount_val'] ?? 0) * $exchangeRate;
            $attributes['base_tax'] = ($attributes['tax'] ?? 0) * $exchangeRate;
            $attributes['base_total'] = ($attributes['total'] ?? 0) * $exchangeRate;

            $item = $invoice->items()->create($attributes);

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
                $tax['company_id'] = $invoice->company_id;
                $tax['exchange_rate'] = $exchangeRate;
                $tax['base_amount'] = $tax['amount'] * $exchangeRate;
                $tax['currency_id'] = $invoice->currency_id;
                $item->taxes()->create($tax);
            }

            if ($customFields) {
                $item->addCustomFields($customFields);
            }
        }
    }

    public static function createTaxes(Invoice $invoice, iterable $taxes): void
    {
        $exchangeRate = (float) ($invoice->exchange_rate ?? 1);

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
            $attributes['company_id'] = $invoice->company_id;
            $attributes['exchange_rate'] = $exchangeRate;
            $attributes['base_amount'] = $attributes['amount'] * $exchangeRate;
            $attributes['currency_id'] = $invoice->currency_id;
            $invoice->taxes()->create($attributes);
        }
    }
}
