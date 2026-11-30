<?php

namespace App\Jobs;

use App\Models\Invoice;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use RuntimeException;

class GenerateInvoicePdfJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public function __construct(
        public Invoice $invoice,
        public bool $deleteExistingFile = false
    ) {
    }

    public function handle(): int
    {
        $result = $this->invoice->generatePDF(
            'invoice',
            $this->invoice->invoice_number,
            $this->deleteExistingFile
        );
        if ($result !== true && $result !== 0) {
            throw new RuntimeException((string) ($result ?: 'Invoice PDF generation failed.'));
        }

        return 0;
    }
}
