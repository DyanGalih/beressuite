<?php

namespace App\Actions\Estimate;

use App\Actions\Action;
use App\Jobs\SendEstimateMailJob;
use App\Models\EmailLog;
use App\Models\Estimate;

class SendEstimate implements Action
{
    public function __invoke(Estimate $estimate, array $data): array
    {
        $payload = $estimate->sendEstimateData($data, false);
        $log = EmailLog::createPending(Estimate::class, $estimate->id, $payload);

        SendEstimateMailJob::dispatch($estimate->id, $payload, $log->id)->afterCommit();

        return [
            'success' => true,
            'type' => 'send',
            'delivery_status' => 'pending',
        ];
    }
}
