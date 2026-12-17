<?php

namespace App\Actions\Invoice;

use App\Actions\Action;
use App\Models\Invoice;
use Illuminate\Support\Facades\DB;

class DeleteInvoices implements Action
{
    public function __invoke(iterable $ids, int|string $companyId): void
    {
        DB::transaction(function () use ($ids, $companyId): void {
            foreach ($ids as $id) {
                $invoice = Invoice::whereCompany($companyId)->find($id);

                if ($invoice) {
                    if ($invoice->transactions()->exists()) {
                        $invoice->transactions()->delete();
                    }

                    $invoice->delete();
                }
            }
        });
    }
}
