<?php

namespace App\Jobs;

use App\Mail\SendPaymentMail;
use App\Models\EmailLog;
use App\Models\Payment;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Mail;
use Throwable;

class SendPaymentMailJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public function __construct(
        public int|string $paymentId,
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
            $payment = Payment::whereCompany($this->data['company_id'])->findOrFail($this->paymentId);
            Mail::to($this->data['to'])->send(new SendPaymentMail($this->data, $payment, $log));
            $log->markSent();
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
