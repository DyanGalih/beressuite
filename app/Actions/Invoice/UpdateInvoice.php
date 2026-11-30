<?php

namespace App\Actions\Invoice;

use App\Actions\Action;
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
        array $data,
        array $items = [],
        array $taxes = [],
        iterable|object|null $customFields = null
    ): Invoice|string {
        $items = $data['items'] ?? $items;
        $taxes = $data['taxes'] ?? $taxes;
        $customFields ??= $data['customFields'] ?? null;

        return DB::transaction(function () use ($invoice, $data, $items, $taxes, $customFields): Invoice|string {
            $invoice = Invoice::whereCompany($invoice->company_id)
                ->lockForUpdate()
                ->findOrFail($invoice->id);
            $customerId = $data['customer_id'] ?? $invoice->customer_id;
            $paidAmount = (int) $invoice->total - (int) $invoice->due_amount;

            if ($paidAmount > 0 && (int) $invoice->customer_id !== (int) $customerId) {
                return 'customer_cannot_be_changed_after_payment_is_added';
            }

            if ((int) ($data['total'] ?? $invoice->total) < $paidAmount) {
                return 'total_invoice_amount_must_be_more_than_paid_amount';
            }

            $serial = (new SerialNumberFormatter())
                ->setModel($invoice)
                ->setCompany($invoice->company_id)
                ->setCustomer($customerId)
                ->setModelObject($invoice->id)
                ->setNextNumbers();

            $oldTotal = (int) $invoice->total;
            $newTotal = (int) ($data['total'] ?? $oldTotal);
            $data['due_amount'] = (int) $invoice->due_amount + ($newTotal - $oldTotal);
            $data['base_due_amount'] = $data['due_amount'] * (float) ($data['exchange_rate'] ?? $invoice->exchange_rate);
            $data['customer_sequence_number'] = $serial->nextCustomerSequenceNumber;

            $invoice->changeInvoiceStatus($data['due_amount'], false);
            $invoice->update(Arr::except($data, [
                'items',
                'taxes',
                'customFields',
                'invoiceSend',
                'subject',
                'body',
            ]));

            if ((string) $invoice->currency_id !== (string) CompanySetting::getSetting('currency', $invoice->company_id)) {
                ExchangeRateLog::addExchangeRateLog($invoice);
            }

            foreach ($invoice->items()->with('fields')->get() as $item) {
                $item->fields()->delete();
            }
            $invoice->items()->delete();
            $invoice->taxes()->delete();

            CreateInvoice::createItems($invoice, $items);
            CreateInvoice::createTaxes($invoice, $taxes);

            if ($customFields) {
                $invoice->updateCustomFields($customFields);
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
}
