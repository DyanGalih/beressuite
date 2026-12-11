<?php

namespace App\Actions\Payment;

use App\Actions\Action;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\Transaction;
use App\Services\SerialNumberFormatter;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Vinkla\Hashids\Facades\Hashids;

class GeneratePayment implements Action
{
    public function __invoke(Transaction $transaction, int|string|null $paymentMethodId = null): Payment
    {
        return DB::transaction(function () use ($transaction, $paymentMethodId): Payment {
            $invoice = Invoice::find($transaction->invoice_id);

            if ((int) $invoice->due_amount <= 0) {
                throw new \RuntimeException('Invoice has no due amount to pay.');
            }

            $serial = (new SerialNumberFormatter())
                ->setModel(new Payment())
                ->setCompany($invoice->company_id)
                ->setCustomer($invoice->customer_id)
                ->setNextNumbers();

            $data['payment_number'] = $serial->getNextNumber();
            $data['payment_date'] = Carbon::now()->format('Y-m-d');
            $data['amount'] = $invoice->due_amount;
            $data['invoice_id'] = $invoice->id;
            $data['payment_method_id'] = $paymentMethodId;
            $data['customer_id'] = $invoice->customer_id;
            $data['exchange_rate'] = $invoice->exchange_rate;
            $data['base_amount'] = $data['amount'] * $data['exchange_rate'];
            $data['currency_id'] = $invoice->currency_id;
            $data['company_id'] = $invoice->company_id;
            $data['transaction_id'] = $transaction->id;

            $payment = Payment::create($data);
            $payment->unique_hash = Hashids::connection(Payment::class)->encode($payment->id);
            $payment->sequence_number = $serial->nextSequenceNumber;
            $payment->customer_sequence_number = $serial->nextCustomerSequenceNumber;
            $payment->save();

            $invoice->subtractInvoicePayment($invoice->due_amount);

            return $payment;
        });
    }
}
