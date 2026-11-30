<?php

namespace App\Actions\Invoice;

use App\Actions\Action;
use App\Models\Invoice;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ChangeInvoiceStatus implements Action
{
    public function __invoke(Invoice $invoice, string $status): Invoice
    {
        if (! in_array($status, [Invoice::STATUS_SENT, Invoice::STATUS_COMPLETED], true)) {
            throw ValidationException::withMessages([
                'status' => 'The requested invoice status transition is not supported.',
            ]);
        }

        return DB::transaction(function () use ($invoice, $status): Invoice {
            $invoice = Invoice::whereCompany($invoice->company_id)
                ->lockForUpdate()
                ->findOrFail($invoice->id);

            if ($status === Invoice::STATUS_SENT) {
                if ($invoice->status === Invoice::STATUS_COMPLETED || $invoice->paid_status === Invoice::STATUS_PAID) {
                    throw ValidationException::withMessages([
                        'status' => 'A paid or completed invoice cannot be marked as sent.',
                    ]);
                }

                $invoice->status = Invoice::STATUS_SENT;
                $invoice->sent = true;
            } elseif ((int) $invoice->due_amount < 0) {
                throw ValidationException::withMessages([
                    'status' => 'An invoice with a negative balance cannot be completed.',
                ]);
            } else {
                $invoice->status = Invoice::STATUS_COMPLETED;
                $invoice->paid_status = Invoice::STATUS_PAID;
                $invoice->due_amount = 0;
                $invoice->base_due_amount = 0;
                $invoice->overdue = false;
            }

            $invoice->save();

            return $invoice;
        });
    }
}
