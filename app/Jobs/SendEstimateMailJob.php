<?php

namespace App\Jobs;

use App\Mail\SendEstimateMail;
use App\Models\EmailLog;
use App\Models\Estimate;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Mail;
use Throwable;

class SendEstimateMailJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public function __construct(
        public int|string $estimateId,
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
            $estimate = Estimate::whereCompany($this->data['company_id'])->findOrFail($this->estimateId);
            Mail::to($this->data['to'])->send(new SendEstimateMail($this->data, $estimate, $log));
            $log->markSent();

            if ($estimate->status === Estimate::STATUS_DRAFT) {
                $estimate->update(['status' => Estimate::STATUS_SENT]);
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
