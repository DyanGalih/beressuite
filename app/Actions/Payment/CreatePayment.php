<?php

namespace App\Actions\Payment;

use App\Actions\Action;
use App\Models\CompanySetting;
use App\Models\ExchangeRateLog;
use App\Models\Invoice;
use App\Models\Payment;
use App\Services\SerialNumberFormatter;
use Illuminate\Support\Facades\DB;
use Vinkla\Hashids\Facades\Hashids;

class CreatePayment implements Action
{
    public function __invoke(array $data, iterable|object|null $customFields = null): Payment
    {
        $customFields ??= $data['customFields'] ?? null;
        unset($data['customFields']);

        return DB::transaction(function () use ($data, $customFields): Payment {
            if (! empty($data['invoice_id'])) {
                $invoice = Invoice::whereCompany($data['company_id'])
                    ->lockForUpdate()
                    ->findOrFail($data['invoice_id']);
                $invoice->subtractInvoicePayment($data['amount']);
            }

            $payment = Payment::create($data);
            $payment->unique_hash = Hashids::connection(Payment::class)->encode($payment->id);

            $serial = (new SerialNumberFormatter())
                ->setModel($payment)
                ->setCompany($payment->company_id)
                ->setCustomer($payment->customer_id)
                ->setNextNumbers();
            $payment->sequence_number = $serial->nextSequenceNumber;
            $payment->customer_sequence_number = $serial->nextCustomerSequenceNumber;
            $payment->save();

            if ((string) $payment->currency_id !== (string) CompanySetting::getSetting('currency', $payment->company_id)) {
                ExchangeRateLog::addExchangeRateLog($payment);
            }

            if ($customFields) {
                $payment->addCustomFields($customFields);
            }

            return Payment::with([
                'customer',
                'invoice',
                'paymentMethod',
                'fields',
            ])->findOrFail($payment->id);
        });
    }
}
