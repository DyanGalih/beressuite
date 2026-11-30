<?php

namespace App\Actions\Payment;

use App\Actions\Action;
use App\Jobs\SendPaymentMailJob;
use App\Models\EmailLog;
use App\Models\Payment;

class SendPayment implements Action
{
    public function __invoke(Payment $payment, array $data): array
    {
        $payload = $payment->sendPaymentData($data, false);
        $log = EmailLog::createPending(Payment::class, $payment->id, $payload);

        SendPaymentMailJob::dispatch($payment->id, $payload, $log->id)->afterCommit();

        return [
            'success' => true,
            'delivery_status' => 'pending',
        ];
    }
}
