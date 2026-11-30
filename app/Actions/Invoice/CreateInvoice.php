<?php

namespace App\Actions\Invoice;

use App\Actions\Action;
use App\Data\Invoice\InvoiceData;
use App\Models\CompanySetting;
use App\Models\ExchangeRateLog;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\Tax;
use App\Services\SerialNumberFormatter;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Vinkla\Hashids\Facades\Hashids;

class CreateInvoice implements Action
{
    public function __invoke(
        array|InvoiceData $data,
        mixed $items = [],
        array $taxes = [],
        iterable|object|null $customFields = null
    ): Invoice {
        if ($data instanceof InvoiceData) {
            $companyId = is_scalar($items) ? $items : ($data->rawPayload['company_id'] ?? null);

            return $this->persist(
                $data->rawPayload,
                $data->items,
                $data->taxes ?? [],
                $data->customFields,
                $companyId,
                (bool) $data->invoiceSend
            );
        }

        $invoiceItems = $data['items'] ?? (is_array($items) ? $items : []);
        $invoiceTaxes = $data['taxes'] ?? $taxes;
        $customFields ??= $data['customFields'] ?? null;

        return $this->persist(
            Arr::except($data, [
                'items',
                'taxes',
                'customFields',
                'invoiceSend',
                'subject',
                'body',
            ]),
            $invoiceItems,
            $invoiceTaxes,
            $customFields,
            $data['company_id'] ?? null,
            (bool) ($data['invoiceSend'] ?? false)
        );
    }

    private function persist(
        array $payload,
        iterable $items,
        iterable $taxes,
        iterable|object|null $customFields,
        int|string|null $companyId,
        bool $send
    ): Invoice {
        return DB::transaction(function () use ($payload, $items, $taxes, $customFields, $companyId, $send): Invoice {
            if ($companyId !== null && empty($payload['company_id'])) {
                $payload['company_id'] = $companyId;
            }

            if ($send) {
                $payload['status'] = Invoice::STATUS_SENT;
            }

            $invoice = Invoice::create($payload);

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

            $companyId ??= $invoice->company_id;
            $companyCurrency = CompanySetting::getSetting('currency', $companyId);
            if ((string) ($payload['currency_id'] ?? $invoice->currency_id) !== (string) $companyCurrency) {
                ExchangeRateLog::addExchangeRateLog($invoice);
            }

            self::createTaxes($invoice, $taxes);

            if ($customFields) {
                $invoice->addCustomFields($customFields);
            }

            return Invoice::with([
                'items',
                'items.taxes',
                'items.taxes.taxType',
                'items.fields',
                'items.fields.customField',
                'customer',
                'company',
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
            $attributes = InvoiceItem::filterItemPayload($attributes);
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
                $tax = Tax::filterTaxPayload($tax);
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
            $attributes = Tax::filterTaxPayload($attributes);
            $attributes['company_id'] = $invoice->company_id;
            $attributes['exchange_rate'] = $exchangeRate;
            $attributes['base_amount'] = $attributes['amount'] * $exchangeRate;
            $attributes['currency_id'] = $invoice->currency_id;
            $invoice->taxes()->create($attributes);
        }
    }
}
