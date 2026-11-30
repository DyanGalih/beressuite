<?php

namespace App\Actions\Invoice;

use App\Actions\Action;
use App\Jobs\SendInvoiceMailJob;
use App\Models\EmailLog;
use App\Models\Invoice;

class SendInvoice implements Action
{
    public function __invoke(Invoice $invoice, array $data): array
    {
        $payload = $invoice->sendInvoiceData($data, false);
        $log = EmailLog::createPending(Invoice::class, $invoice->id, $payload);

        SendInvoiceMailJob::dispatch($invoice->id, $payload, $log->id)->afterCommit();

        return [
            'success' => true,
            'type' => 'send',
            'delivery_status' => 'pending',
        ];
    }
}
