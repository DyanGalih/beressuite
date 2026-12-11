<?php

namespace App\Actions\Payment;

use App\Actions\Action;
use App\Data\Payment\PaymentData;
use App\Models\CompanySetting;
use App\Models\ExchangeRateLog;
use App\Models\Invoice;
use App\Models\Payment;
use App\Services\SerialNumberFormatter;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;

class UpdatePayment implements Action
{
    public function __invoke(
        Payment $payment,
        array|PaymentData $data,
        mixed $companyId = null,
        iterable|object|null $customFields = null
    ): Payment {
        if ($data instanceof PaymentData) {
            $companyId ??= $payment->company_id;
            $customFields ??= $data->customFields;
            $payload = Arr::except($data->rawPayload, [
                'customFields',
                'use_custom_number',
                'subject',
                'body',
                'send',
                'invoiceSend',
            ]);
            $amount = $data->amount;
            $customerId = $data->customer_id;
            $invoiceId = array_key_exists('invoice_id', $payload)
                ? $data->invoice_id
                : $payment->invoice_id;

            if (empty($payload)) {
                $payload = [
                    'payment_date' => $data->payment_date,
                    'payment_number' => $data->payment_number,
                    'amount' => $amount,
                    'customer_id' => $customerId,
                    'payment_method_id' => $data->payment_method_id,
                    'invoice_id' => $invoiceId,
                    'notes' => $data->notes,
                ];
            }
        } else {
            $customFields ??= $data['customFields'] ?? null;
            $payload = Arr::except($data, [
                'customFields',
                'use_custom_number',
                'subject',
                'body',
                'send',
                'invoiceSend',
            ]);
            $amount = $payload['amount'];
            $customerId = $payload['customer_id'] ?? $payment->customer_id;
            $invoiceId = array_key_exists('invoice_id', $payload) ? $payload['invoice_id'] : $payment->invoice_id;
            $companyId ??= $payment->company_id;
        }

        return DB::transaction(function () use ($payment, $payload, $amount, $customerId, $invoiceId, $companyId, $customFields): Payment {
            $payment = Payment::whereCompany($companyId)
                ->lockForUpdate()
                ->findOrFail($payment->id);
            $oldInvoiceId = $payment->invoice_id;

            if ($oldInvoiceId && ($invoiceId === null || (int) $oldInvoiceId !== (int) $invoiceId)) {
                Invoice::whereCompany($companyId)
                    ->lockForUpdate()
                    ->findOrFail($oldInvoiceId)
                    ->addInvoicePayment($payment->amount);
            }

            if ($invoiceId && (! $oldInvoiceId || (int) $oldInvoiceId !== (int) $invoiceId)) {
                Invoice::whereCompany($companyId)
                    ->lockForUpdate()
                    ->findOrFail($invoiceId)
                    ->subtractInvoicePayment($amount);
            }

            if ($oldInvoiceId && $invoiceId && (int) $oldInvoiceId === (int) $invoiceId && (int) $amount !== (int) $payment->amount) {
                $invoice = Invoice::whereCompany($companyId)
                    ->lockForUpdate()
                    ->findOrFail($oldInvoiceId);
                $invoice->addInvoicePayment($payment->amount);
                $invoice->subtractInvoicePayment($amount);
            }

            $payload['amount'] = $amount;
            $payload['customer_id'] = $customerId;
            if (array_key_exists('invoice_id', $payload) || $invoiceId !== $payment->invoice_id) {
                $payload['invoice_id'] = $invoiceId;
            }

            $serial = (new SerialNumberFormatter())
                ->setModel($payment)
                ->setCompany($companyId)
                ->setCustomer($customerId)
                ->setModelObject($payment->id)
                ->setNextNumbers();
            $payload['customer_sequence_number'] = $serial->nextCustomerSequenceNumber;
            $payment->update($payload);

            $companyCurrency = CompanySetting::getSetting('currency', $companyId);
            if ((string) ($payload['currency_id'] ?? $payment->currency_id) !== (string) $companyCurrency) {
                ExchangeRateLog::addExchangeRateLog($payment);
            }

            if ($customFields) {
                $payment->updateCustomFields($customFields);
            }

            $payment->flushDetailCacheAfterCommit();

            return Payment::with([
                'customer.currency',
                'company',
                'invoice',
                'paymentMethod',
                'currency',
                'transaction',
                'fields.customField.company',
                'fields.company',
            ])->findOrFail($payment->id);
        });
    }
}
