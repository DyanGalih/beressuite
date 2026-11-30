<?php

namespace App\Http\Controllers\V1\Admin\Invoice;

use App\Actions\Invoice\CreateInvoice;
use App\Actions\Invoice\UpdateInvoice;
use App\Http\Controllers\Controller;
use App\Http\Requests\DeleteInvoiceRequest;
use App\Http\Requests\InvoicesRequest;
use App\Http\Resources\InvoiceResource;
use App\Jobs\GenerateInvoicePdfJob;
use App\Models\Invoice;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class InvoicesController extends Controller
{
    public function index(Request $request): AnonymousResourceCollection
    {
        $this->authorize('viewAny', Invoice::class);

        $limit = $request->input('limit', 10);

        $invoices = Invoice::whereCompany($request->header('company'))
            ->join('customers', function ($join) use ($request) {
                $join->on('customers.id', '=', 'invoices.customer_id')
                    ->where('customers.company_id', $request->header('company'));
            })
            ->applyFilters($request->all())
            ->select('invoices.*', 'customers.name')
            ->latest()
            ->paginateData($limit);

        return (InvoiceResource::collection($invoices))
            ->additional(['meta' => [
                'invoice_total_count' => Invoice::whereCompany($request->header('company'))->count(),
            ]]);
    }

    public function store(InvoicesRequest $request): InvoiceResource
    {
        $this->authorize('create', Invoice::class);

        $invoice = app(CreateInvoice::class)(
            $request->getInvoicePayload(),
            $request->input('items', []),
            $request->input('taxes', []),
            $request->input('customFields')
        );

        if ($request->has('invoiceSend')) {
            app(\App\Actions\Invoice\SendInvoice::class)($invoice, $request->only([
                'from',
                'to',
                'subject',
                'body',
            ]));
        }

        GenerateInvoicePdfJob::dispatch($invoice)->afterCommit();

        return new InvoiceResource($invoice);
    }

    public function show(Request $request, Invoice $invoice): InvoiceResource
    {
        $this->authorize('view', $invoice);

        return new InvoiceResource($invoice);
    }

    public function update(InvoicesRequest $request, Invoice $invoice): InvoiceResource|JsonResponse
    {
        $this->authorize('update', $invoice);

        $invoice = app(UpdateInvoice::class)(
            $invoice,
            $request->getInvoicePayload(),
            $request->input('items', []),
            $request->input('taxes', []),
            $request->input('customFields')
        );

        if (is_string($invoice)) {
            return respondJson($invoice, $invoice);
        }

        GenerateInvoicePdfJob::dispatch($invoice, true)->afterCommit();

        return new InvoiceResource($invoice);
    }

    public function delete(DeleteInvoiceRequest $request): JsonResponse
    {
        $this->authorize('delete multiple invoices');

        Invoice::deleteInvoices($request->ids);

        return response()->json([
            'success' => true,
        ]);
    }
}
