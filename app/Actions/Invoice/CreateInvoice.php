<?php

namespace App\Actions\Invoice;

use App\Actions\Action;
use App\Data\Invoice\InvoiceData;
use App\Models\CompanySetting;
use App\Models\CustomField;
use App\Models\ExchangeRateLog;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\Tax;
use App\Services\SerialNumberFormatter;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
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
            $payload = Arr::except($data->rawPayload, [
                'customFields',
                'invoiceSend',
                'subject',
                'use_custom_number',
                'body',
            ]);
            $payload['invoice_number'] = $data->invoice_number;

            return $this->persist(
                $payload,
                $data->items,
                $data->taxes ?? [],
                $data->customFields,
                $companyId,
                (bool) $data->invoiceSend,
                $data->useCustomNumber
            );
        }

        $invoiceItems = $data['items'] ?? (is_array($items) ? $items : []);
        $invoiceTaxes = $data['taxes'] ?? $taxes;
        $customFields ??= $data['customFields'] ?? null;
        $useCustomNumber = (bool) ($data['use_custom_number'] ?? false);

        return $this->persist(
            Arr::except($data, [
                'items',
                'taxes',
                'customFields',
                'invoiceSend',
                'use_custom_number',
                'subject',
                'body',
            ]),
            $invoiceItems,
            $invoiceTaxes,
            $customFields,
            $data['company_id'] ?? null,
            (bool) ($data['invoiceSend'] ?? false),
            $useCustomNumber
        );
    }

    private function persist(
        array $payload,
        iterable $items,
        iterable $taxes,
        iterable|object|null $customFields,
        int|string|null $companyId,
        bool $send,
        bool $useCustomNumber
    ): Invoice {
        return DB::transaction(function () use ($payload, $items, $taxes, $customFields, $companyId, $send, $useCustomNumber): Invoice {
            if ($companyId !== null) {
                $payload['company_id'] = $companyId;
            }

            if ($send) {
                $payload['status'] = Invoice::STATUS_SENT;
            }

            $invoiceModel = new Invoice();
            $serial = (new SerialNumberFormatter())
                ->setModel($invoiceModel)
                ->setCompany($payload['company_id'] ?? null)
                ->setCustomer($payload['customer_id'] ?? null)
                ->setNextNumbers();

            if ($useCustomNumber) {
                $invoiceNumber = $payload['invoice_number'] ?? null;

                if ($invoiceNumber === null || $invoiceNumber === '') {
                    throw ValidationException::withMessages([
                        'invoice_number' => ['The invoice number field is required.'],
                    ]);
                }

                if (Invoice::whereCompany($payload['company_id'])
                    ->where('invoice_number', $invoiceNumber)
                    ->exists()) {
                    throw ValidationException::withMessages([
                        'invoice_number' => ['The invoice number has already been taken.'],
                    ]);
                }
            } else {
                $payload['invoice_number'] = $serial->getNextNumber();
            }

            $payload['sequence_number'] = $serial->nextSequenceNumber;
            $payload['customer_sequence_number'] = $serial->nextCustomerSequenceNumber;
            $invoice = Invoice::create($payload);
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
                self::assertCustomFieldsBelongToCompany($customFields, $invoice->company_id);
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
                self::assertCustomFieldsBelongToCompany($customFields, $invoice->company_id);
                $item->addCustomFields($customFields);
            }
        }
    }

    /**
     * Reject custom-field references that do not belong to the invoice's company,
     * so cross-tenant field ids are never persisted or eager-loaded back.
     */
    private static function assertCustomFieldsBelongToCompany(iterable|object|null $customFields, int|string $companyId): void
    {
        $ids = [];

        foreach ($customFields ?? [] as $field) {
            $field = (array) $field;

            if (($field['id'] ?? null) !== null) {
                $ids[] = $field['id'];
            }
        }

        $ids = array_values(array_unique($ids));

        if ($ids === []) {
            return;
        }

        if (CustomField::whereCompany($companyId)->whereIn('id', $ids)->count() !== count($ids)) {
            throw ValidationException::withMessages([
                'customFields' => 'The custom field does not belong to this company.',
            ]);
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
