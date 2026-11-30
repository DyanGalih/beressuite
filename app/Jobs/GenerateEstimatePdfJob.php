<?php

namespace App\Jobs;

use App\Models\Estimate;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use RuntimeException;

class GenerateEstimatePdfJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public function __construct(
        public Estimate $estimate,
        public bool $deleteExistingFile = false
    ) {
    }

    public function handle(): int
    {
        $result = $this->estimate->generatePDF(
            'estimate',
            $this->estimate->estimate_number,
            $this->deleteExistingFile
        );
        if ($result !== true && $result !== 0) {
            throw new RuntimeException((string) ($result ?: 'Estimate PDF generation failed.'));
        }

        return 0;
    }
}
