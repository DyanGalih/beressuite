<?php

namespace App\Http\Controllers\V1\Admin\Invoice;

use App\Actions\Invoice\CreateInvoice;
use App\Actions\Invoice\DeleteInvoices;
use App\Actions\Invoice\SendInvoice;
use App\Actions\Invoice\UpdateInvoice;
use App\Data\Invoice\InvoiceData;
use App\Data\Invoice\InvoiceTableData;
use App\Http\Controllers\Controller;
use App\Http\Requests\DeleteInvoiceRequest;
use App\Http\Requests\InvoicesRequest;
use App\Http\Resources\InvoiceResource;
use App\Jobs\GenerateInvoicePdfJob;
use App\Models\Invoice;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Resources\Json\JsonResource;

class InvoicesController extends Controller
{
    public function index(Request $request): AnonymousResourceCollection
    {
        $this->authorize('viewAny', Invoice::class);

        $limit = $request->input('limit', 10);

        $invoices = Invoice::whereCompany($request->header('company'))
            ->with(['customer.currency', 'currency'])
            ->join('customers', 'customers.id', '=', 'invoices.customer_id')
            ->applyFilters($request->all())
            ->select([
                'invoices.id',
                'invoices.company_id',
                'invoices.customer_id',
                'invoices.currency_id',
                'invoices.invoice_number',
                'invoices.invoice_date',
                'invoices.due_date',
                'invoices.status',
                'invoices.paid_status',
                'invoices.total',
                'invoices.due_amount',
                'invoices.overdue',
                'invoices.unique_hash',
                'invoices.created_at',
            ])
            ->latest('invoices.created_at')
            ->paginateData($limit);

        $invoices = $invoices instanceof LengthAwarePaginator
            ? $invoices->through(fn (Invoice $invoice) => InvoiceTableData::fromModel($invoice))
            : $invoices->map(fn (Invoice $invoice) => InvoiceTableData::fromModel($invoice));

        return (JsonResource::collection($invoices))
            ->additional(['meta' => [
                'invoice_total_count' => Invoice::whereCompany($request->header('company'))->count(),
            ]]);
    }

    public function store(InvoicesRequest $request, CreateInvoice $createInvoice, SendInvoice $sendInvoice): InvoiceResource|JsonResponse
    {
        $this->authorize('create', Invoice::class);

        $data = InvoiceData::fromRequest($request);
        $invoice = $createInvoice($data, $request->header('company'));

        if ($data->invoiceSend) {
            $sendInvoice($invoice, $request->only([
                'from',
                'to',
                'subject',
                'body',
            ]));
        }

        GenerateInvoicePdfJob::dispatch($invoice)->afterCommit();

        return (new InvoiceResource($invoice))
            ->response()
            ->setStatusCode(201);
    }

    public function show(Request $request, Invoice $invoice): InvoiceResource|JsonResponse
    {
        $this->authorize('view', $invoice);
        abort_unless((string) $invoice->company_id === (string) $request->header('company'), 403, 'Resource does not belong to the active company.');

        $payload = Invoice::rememberDetailPayload(
            'admin',
            $invoice->company_id,
            $invoice->id,
            function () use ($invoice, $request): array {
                $invoice->refresh()->load([
                    'taxes.taxType',
                    'items.taxes.taxType',
                    'items.fields.customField',
                    'items.fields.company',
                    'fields.customField',
                    'fields.company',
                    'customer.billingAddress.country',
                    'customer.shippingAddress.country',
                    'customer.currency',
                    'customer.fields.customField',
                    'customer.fields.company',
                    'customer.company',
                ]);

                return (new InvoiceResource($invoice))->toResponse($request)->getData(true)['data'];
            }
        );

        return response()->json(['data' => $payload]);
    }

    public function update(InvoicesRequest $request, Invoice $invoice, UpdateInvoice $updateInvoice): InvoiceResource|JsonResponse
    {
        $this->authorize('update', $invoice);

        $data = InvoiceData::fromRequest($request);
        $result = $updateInvoice($invoice, $data, $request->header('company'));

        if (is_string($result)) {
            return respondJson($result, $result);
        }

        GenerateInvoicePdfJob::dispatch($result, true)->afterCommit();

        return new InvoiceResource($result);
    }

    public function delete(DeleteInvoiceRequest $request, DeleteInvoices $deleteInvoices): JsonResponse
    {
        $this->authorize('delete multiple invoices');

        $deleteInvoices($request->ids, $request->header('company'));

        return response()->json([
            'success' => true,
        ]);
    }
}
