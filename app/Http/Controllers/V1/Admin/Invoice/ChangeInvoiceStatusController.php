<?php

namespace App\Http\Controllers\V1\Admin\Invoice;

use App\Actions\Invoice\ChangeInvoiceStatus;
use App\Http\Controllers\Controller;
use App\Models\Invoice;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ChangeInvoiceStatusController extends Controller
{
    public function __invoke(Request $request, Invoice $invoice): JsonResponse
    {
        $this->authorize('send invoice', $invoice);

        app(ChangeInvoiceStatus::class)($invoice, (string) $request->input('status'));

        return response()->json([
            'success' => true,
        ]);
    }
}
