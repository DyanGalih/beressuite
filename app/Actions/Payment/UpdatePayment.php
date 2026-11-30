<?php

namespace App\Actions\Payment;

use App\Actions\Action;
use App\Models\CompanySetting;
use App\Models\ExchangeRateLog;
use App\Models\Invoice;
use App\Models\Payment;
use App\Services\SerialNumberFormatter;
use Illuminate\Support\Facades\DB;

class UpdatePayment implements Action
{
    public function __invoke(
        Payment $payment,
        array $data,
        iterable|object|null $customFields = null
    ): Payment {
        $customFields ??= $data['customFields'] ?? null;
        unset($data['customFields']);

        return DB::transaction(function () use ($payment, $data, $customFields): Payment {
            $payment = Payment::whereCompany($payment->company_id)
                ->lockForUpdate()
                ->findOrFail($payment->id);
            $oldInvoiceId = $payment->invoice_id;
            $newInvoiceId = $data['invoice_id'] ?? null;
            $companyId = $payment->company_id;

            if ($newInvoiceId && (! $oldInvoiceId || (int) $oldInvoiceId !== (int) $newInvoiceId)) {
                Invoice::whereCompany($companyId)
                    ->lockForUpdate()
                    ->findOrFail($newInvoiceId)
                    ->subtractInvoicePayment($data['amount']);
            }

            if ($oldInvoiceId && (! $newInvoiceId || (int) $oldInvoiceId !== (int) $newInvoiceId)) {
                Invoice::whereCompany($companyId)
                    ->lockForUpdate()
                    ->findOrFail($oldInvoiceId)
                    ->addInvoicePayment($payment->amount);
            }

            if ($oldInvoiceId && $newInvoiceId && (int) $oldInvoiceId === (int) $newInvoiceId
                && (int) $data['amount'] !== (int) $payment->amount) {
                $invoice = Invoice::whereCompany($companyId)
                    ->lockForUpdate()
                    ->findOrFail($oldInvoiceId);
                $invoice->addInvoicePayment($payment->amount);
                $invoice->subtractInvoicePayment($data['amount']);
            }

            $serial = (new SerialNumberFormatter())
                ->setModel($payment)
                ->setCompany($companyId)
                ->setCustomer($data['customer_id'] ?? $payment->customer_id)
                ->setModelObject($payment->id)
                ->setNextNumbers();
            $data['customer_sequence_number'] = $serial->nextCustomerSequenceNumber;
            $payment->update($data);

            if ((string) $payment->currency_id !== (string) CompanySetting::getSetting('currency', $companyId)) {
                ExchangeRateLog::addExchangeRateLog($payment);
            }

            if ($customFields) {
                $payment->updateCustomFields($customFields);
            }

            return Payment::with([
                'customer',
                'invoice',
                'paymentMethod',
            ])->findOrFail($payment->id);
        });
    }
}
