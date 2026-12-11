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
    public function __invoke(array $ids, int|string $companyId): bool
    {
        return DB::transaction(function () use ($ids, $companyId): bool {
            foreach ($ids as $id) {
                $customer = Customer::whereCompany($companyId)->find($id);
                if ($customer) {
                    $customer->estimates()->delete();

                    foreach ($customer->invoices()->lazyById() as $invoice) {
                        $invoice->transactions()->delete();
                        $invoice->delete();
                    }

                    $paymentTargets = $customer->payments()
                        ->get(['id', 'company_id', 'invoice_id'])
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

                    if ($paymentTargets !== []) {
                        Payment::flushDetailCacheTargetsAfterCommit($paymentTargets);
                    }
                    $customer->payments()->delete();

                    $customer->addresses()->delete();
                    $customer->expenses()->delete();

                    foreach ($customer->recurringInvoices()->lazyById() as $recurringInvoice) {
                        $recurringInvoice->items()->delete();
                        $recurringInvoice->delete();
                    }

                    $customer->delete();
                }
            }

            return true;
        });
    }
}
