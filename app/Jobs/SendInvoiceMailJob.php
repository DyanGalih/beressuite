<?php

namespace App\Jobs;

use App\Mail\SendInvoiceMail;
use App\Models\EmailLog;
use App\Models\Invoice;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Mail;
use Throwable;

class SendInvoiceMailJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public function __construct(
        public int|string $invoiceId,
        public array $data,
        public int $emailLogId
    ) {
    }

    public function handle(): void
    {
        $log = EmailLog::findOrFail($this->emailLogId);
        if ($log->status === 'sent') {
            return;
        }

        try {
            $invoice = Invoice::whereCompany($this->data['company_id'])->findOrFail($this->invoiceId);
            Mail::to($this->data['to'])->send(new SendInvoiceMail($this->data, $invoice, $log));
            $log->markSent();

            if ($invoice->status === Invoice::STATUS_DRAFT) {
                $invoice->update([
                    'status' => Invoice::STATUS_SENT,
                    'sent' => true,
                ]);
            }
        } catch (Throwable $exception) {
            $log->markFailed($exception);

            throw $exception;
        }
    }

    public function failed(Throwable $exception): void
    {
        EmailLog::find($this->emailLogId)?->markFailed($exception);
    }
}
