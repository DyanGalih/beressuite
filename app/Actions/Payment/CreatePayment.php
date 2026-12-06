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
use Illuminate\Validation\ValidationException;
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
            $payload = Arr::except($data->rawPayload, ['use_custom_number']);
            $amount = $data->amount;
            $invoiceId = $data->invoice_id;
            $useCustomNumber = $data->useCustomNumber;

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
            } else {
                $payload['payment_number'] = $data->payment_number;
            }
        } else {
            $customFields ??= $data['customFields'] ?? null;
            $useCustomNumber = (bool) ($data['use_custom_number'] ?? false);
            $payload = Arr::except($data, ['customFields', 'use_custom_number']);
            $amount = $payload['amount'];
            $invoiceId = $payload['invoice_id'] ?? null;
            $companyId ??= $payload['company_id'] ?? null;
        }

        return DB::transaction(function () use ($payload, $amount, $invoiceId, $companyId, $customFields, $useCustomNumber): Payment {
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

            $paymentModel = new Payment();
            $serial = (new SerialNumberFormatter())
                ->setModel($paymentModel)
                ->setCompany($payload['company_id'] ?? null)
                ->setCustomer($payload['customer_id'] ?? null)
                ->setNextNumbers();

            if ($useCustomNumber) {
                $paymentNumber = $payload['payment_number'] ?? null;

                if ($paymentNumber === null || $paymentNumber === '') {
                    throw ValidationException::withMessages([
                        'payment_number' => ['The payment number field is required.'],
                    ]);
                }

                if (Payment::whereCompany($payload['company_id'])
                    ->where('payment_number', $paymentNumber)
                    ->exists()) {
                    throw ValidationException::withMessages([
                        'payment_number' => ['The payment number has already been taken.'],
                    ]);
                }
            } else {
                $payload['payment_number'] = $serial->getNextNumber();
            }

            $payload['sequence_number'] = $serial->nextSequenceNumber;
            $payload['customer_sequence_number'] = $serial->nextCustomerSequenceNumber;
            $payment = Payment::create($payload);
            $payment->unique_hash = Hashids::connection(Payment::class)->encode($payment->id);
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
