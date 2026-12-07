<?php

namespace App\Actions\Customer;

use App\Actions\Action;
use App\Models\Customer;
use App\Models\Payment;
use Illuminate\Support\Facades\DB;

class DeleteCustomers implements Action
{
    /**
     * @param array<int|string> $ids
     */
    public function __invoke(array $ids): bool
    {
        return DB::transaction(function () use ($ids): bool {
            foreach ($ids as $id) {
                $customer = Customer::find($id);
                if ($customer) {
                    $customer->load([
                        'estimates',
                        'invoices.transactions',
                        'payments',
                        'addresses',
                        'expenses',
                        'recurringInvoices.items',
                    ]);

                    if ($customer->estimates->isNotEmpty()) {
                        $customer->estimates()->delete();
                    }

                    if ($customer->invoices->isNotEmpty()) {
                        foreach ($customer->invoices as $invoice) {
                            if ($invoice->transactions->isNotEmpty()) {
                                $invoice->transactions()->delete();
                            }
                            $invoice->delete();
                        }
                    }

                    if ($customer->payments->isNotEmpty()) {
                        $paymentTargets = $customer->payments
                            ->flatMap(static fn (Payment $payment): array => array_filter([
                                [
                                    'entity' => 'payment',
                                    'company_id' => $payment->company_id,
                                    'id' => $payment->id,
                                ],
                                $payment->invoice_id !== null
                                    ? [
                                        'entity' => 'invoice',
                                        'company_id' => $payment->company_id,
                                        'id' => $payment->invoice_id,
                                    ]
                                    : null,
                                ]))
                            ->all();

                        $customer->payments()->delete();
                        Payment::flushDetailCacheTargetsAfterCommit($paymentTargets);
                    }

                    if ($customer->addresses->isNotEmpty()) {
                        $customer->addresses()->delete();
                    }

                    if ($customer->expenses->isNotEmpty()) {
                        $customer->expenses()->delete();
                    }

                    if ($customer->recurringInvoices->isNotEmpty()) {
                        foreach ($customer->recurringInvoices as $recurringInvoice) {
                            if ($recurringInvoice->items->isNotEmpty()) {
                                $recurringInvoice->items()->delete();
                            }

                            $recurringInvoice->delete();
                        }
                    }

                    $customer->delete();
                }
            }

            return true;
        });
    }
}
