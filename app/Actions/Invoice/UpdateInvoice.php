<?php

namespace App\Actions\Invoice;

use App\Actions\Action;
use App\Data\Invoice\InvoiceData;
use App\Models\CompanySetting;
use App\Models\ExchangeRateLog;
use App\Models\Invoice;
use App\Services\SerialNumberFormatter;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;

class UpdateInvoice implements Action
{
    public function __invoke(
        Invoice $invoice,
        array|InvoiceData $data,
        mixed $items = null,
        mixed $taxes = null,
        iterable|object|null $customFields = null
    ): Invoice|string {
        if ($data instanceof InvoiceData) {
            $companyId = is_scalar($items) ? $items : $invoice->company_id;
            $invoiceItems = $data->items;
            $invoiceTaxes = $data->taxes ?? [];
            $customFields = $data->customFields;
            $payload = Arr::except($data->rawPayload, [
                'customFields',
                'invoiceSend',
                'send',
                'use_custom_number',
                'subject',
                'body',
            ]);
            $customerId = $data->customer_id;
            $total = $data->total;
        } else {
            $companyId = $invoice->company_id;
            $invoiceItems = is_array($items) ? $items : ($data['items'] ?? []);
            $invoiceTaxes = is_array($taxes) ? $taxes : ($data['taxes'] ?? []);
            $customFields ??= $data['customFields'] ?? null;
            $payload = Arr::except($data, [
                'items',
                'taxes',
                'customFields',
                'invoiceSend',
                'send',
                'use_custom_number',
                'subject',
                'body',
            ]);
            $customerId = $payload['customer_id'] ?? $invoice->customer_id;
            $total = $payload['total'] ?? $invoice->total;
        }

        return DB::transaction(function () use ($invoice, $payload, $invoiceItems, $invoiceTaxes, $customFields, $companyId, $customerId, $total): Invoice|string {
            $invoice = Invoice::whereCompany($invoice->company_id)
                ->lockForUpdate()
                ->findOrFail($invoice->id);

            $paidAmount = (int) $invoice->total - (int) $invoice->due_amount;
            if ($paidAmount > 0 && (int) $invoice->customer_id !== (int) $customerId) {
                return 'customer_cannot_be_changed_after_payment_is_added';
            }

            if ((int) $total < $paidAmount) {
                return 'total_invoice_amount_must_be_more_than_paid_amount';
            }

            $invoice->invalidateGeneratedPDF('invoice');

            $serial = (new SerialNumberFormatter())
                ->setModel($invoice)
                ->setCompany($invoice->company_id)
                ->setCustomer($customerId)
                ->setModelObject($invoice->id)
                ->setNextNumbers();

            $oldTotal = (int) $invoice->total;
            $newTotal = (int) $total;
            $payload['customer_id'] = $customerId;
            $payload['due_amount'] = (int) $invoice->due_amount + ($newTotal - $oldTotal);
            $payload['base_due_amount'] = $payload['due_amount'] * (float) ($payload['exchange_rate'] ?? $invoice->exchange_rate);
            $payload['customer_sequence_number'] = $serial->nextCustomerSequenceNumber;

            $invoice->changeInvoiceStatus($payload['due_amount']);
            $invoice->update($payload);

            $companyId ??= $invoice->company_id;
            $companyCurrency = CompanySetting::getSetting('currency', $companyId);
            if ((string) ($payload['currency_id'] ?? $invoice->currency_id) !== (string) $companyCurrency) {
                ExchangeRateLog::addExchangeRateLog($invoice);
            }

            foreach ($invoice->items()->with('fields')->get() as $item) {
                $item->fields()->delete();
            }
            $invoice->items()->delete();
            $invoice->taxes()->delete();

            self::createItems($invoice, $invoiceItems);
            self::createTaxes($invoice, $invoiceTaxes);

            if ($customFields) {
                $invoice->updateCustomFields($customFields);
            }

            $invoice->flushDetailCacheAfterCommit();

            return Invoice::with([
                'items',
                'items.taxes',
                'items.taxes.taxType',
                'items.fields',
                'items.fields.customField',
                'customer',
                'company',
                'taxes',
                'fields',
                'fields.customField',
            ])->findOrFail($invoice->id);
        });
    }

    public static function createItems(Invoice $invoice, iterable $invoiceItems): void
    {
        CreateInvoice::createItems($invoice, $invoiceItems);
    }

    public static function createTaxes(Invoice $invoice, iterable $taxes): void
    {
        CreateInvoice::createTaxes($invoice, $taxes);
    }
}
