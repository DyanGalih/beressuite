<?php

namespace App\Http\Controllers\V1\Admin\Invoice;

use App\Actions\Invoice\SendInvoice;
use App\Http\Controllers\Controller;
use App\Http\Requests\SendInvoiceRequest;
use App\Models\Invoice;
use Illuminate\Http\JsonResponse;

class SendInvoiceController extends Controller
{
    public function __invoke(SendInvoiceRequest $request, Invoice $invoice): JsonResponse
    {
        $this->authorize('send invoice', $invoice);

        $response = app(SendInvoice::class)($invoice, $request->validated());

        return response()->json($response);
    }
}
