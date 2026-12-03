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
use Vinkla\Hashids\Facades\Hashids;

class CreatePayment implements Action
{
    public function __invoke(
        array|PaymentData $data,
        mixed $companyId = null,
        iterable|object|null $customFields = null
    ): Payment {
        if ($data instanceof PaymentData) {
            $companyId ??= $data->rawPayload['company_id'] ?? null;
            $customFields ??= $data->customFields;
            $payload = $data->rawPayload;
            $amount = $data->amount;
            $invoiceId = $data->invoice_id;

            if (empty($payload)) {
                $exchangeRate = $data->exchange_rate ?? 1;
                $payload = [
                    'company_id' => $companyId,
                    'payment_date' => $data->payment_date,
                    'payment_number' => $data->payment_number,
                    'amount' => $amount,
                    'base_amount' => $amount * $exchangeRate,
                    'customer_id' => $data->customer_id,
                    'payment_method_id' => $data->payment_method_id,
                    'invoice_id' => $invoiceId,
                    'notes' => $data->notes,
                    'currency_id' => $data->currency_id,
                    'exchange_rate' => $exchangeRate,
                ];
            }
        } else {
            $customFields ??= $data['customFields'] ?? null;
            $payload = Arr::except($data, ['customFields']);
            $amount = $payload['amount'];
            $invoiceId = $payload['invoice_id'] ?? null;
            $companyId ??= $payload['company_id'] ?? null;
        }

        return DB::transaction(function () use ($payload, $amount, $invoiceId, $companyId, $customFields): Payment {
            if ($companyId !== null) {
                $payload['company_id'] = $companyId;
            }
            $payload['amount'] = $amount;
            if ($invoiceId !== null || array_key_exists('invoice_id', $payload)) {
                $payload['invoice_id'] = $invoiceId;
            }

            if ($invoiceId !== null) {
                Invoice::whereCompany($companyId)
                    ->lockForUpdate()
                    ->findOrFail($invoiceId)
                    ->subtractInvoicePayment($amount);
            }

            $payment = Payment::create($payload);
            $payment->unique_hash = Hashids::connection(Payment::class)->encode($payment->id);

            $serial = (new SerialNumberFormatter())
                ->setModel($payment)
                ->setCompany($payment->company_id)
                ->setCustomer($payment->customer_id)
                ->setNextNumbers();

            $payment->sequence_number = $serial->nextSequenceNumber;
            $payment->customer_sequence_number = $serial->nextCustomerSequenceNumber;
            $payment->save();

            $companyId ??= $payment->company_id;
            $companyCurrency = CompanySetting::getSetting('currency', $companyId);
            if ((string) ($payload['currency_id'] ?? $payment->currency_id) !== (string) $companyCurrency) {
                ExchangeRateLog::addExchangeRateLog($payment);
            }

            if ($customFields) {
                $payment->addCustomFields($customFields);
            }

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
