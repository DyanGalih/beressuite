<?php

namespace App\Actions\Estimate;

use App\Actions\Action;
use App\Actions\Invoice\CreateInvoice;
use App\Models\CompanySetting;
use App\Models\Estimate;
use App\Models\Invoice;
use App\Services\SerialNumberFormatter;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Vinkla\Hashids\Facades\Hashids;

class ConvertEstimate implements Action
{
    public function __invoke(Estimate $estimate, int|string|null $actorId = null): Invoice
    {
        return DB::transaction(function () use ($estimate, $actorId): Invoice {
            $source = Estimate::whereCompany($estimate->company_id)
                ->with(['items.taxes', 'customer', 'taxes'])
                ->lockForUpdate()
                ->findOrFail($estimate->id);
            $companyId = $source->company_id;
            $serial = (new SerialNumberFormatter())
                ->setModel(new Invoice())
                ->setCompany($companyId)
                ->setCustomer($source->customer_id)
                ->setNextNumbers();
            $dueDate = null;

            if (CompanySetting::getSetting('invoice_set_due_date_automatically', $companyId) === 'YES') {
                $days = (int) (CompanySetting::getSetting('invoice_due_date_days', $companyId) ?? 0);
                $dueDate = Carbon::now()->addDays($days)->format('Y-m-d');
            }

            $invoice = Invoice::create([
                'creator_id' => $actorId ?? $source->creator_id,
                'invoice_date' => Carbon::now()->format('Y-m-d'),
                'due_date' => $dueDate,
                'invoice_number' => $serial->getNextNumber(
                    CompanySetting::getSetting('invoice_number_format', $companyId)
                ),
                'sequence_number' => $serial->nextSequenceNumber,
                'customer_sequence_number' => $serial->nextCustomerSequenceNumber,
                'reference_number' => $serial->getNextNumber(
                    CompanySetting::getSetting('invoice_number_format', $companyId)
                ),
                'customer_id' => $source->customer_id,
                'company_id' => $companyId,
                'template_name' => $source->getInvoiceTemplateName(),
                'status' => Invoice::STATUS_DRAFT,
                'paid_status' => Invoice::STATUS_UNPAID,
                'sub_total' => $source->sub_total,
                'discount' => $source->discount,
                'discount_type' => $source->discount_type,
                'discount_val' => $source->discount_val,
                'total' => $source->total,
                'due_amount' => $source->total,
                'tax_per_item' => $source->tax_per_item,
                'discount_per_item' => $source->discount_per_item,
                'tax' => $source->tax,
                'notes' => $source->notes,
                'exchange_rate' => $source->exchange_rate,
                'base_discount_val' => $source->discount_val * $source->exchange_rate,
                'base_sub_total' => $source->sub_total * $source->exchange_rate,
                'base_total' => $source->total * $source->exchange_rate,
                'base_tax' => $source->tax * $source->exchange_rate,
                'base_due_amount' => $source->total * $source->exchange_rate,
                'currency_id' => $source->currency_id,
                'sales_tax_type' => $source->sales_tax_type,
                'sales_tax_address_type' => $source->sales_tax_address_type,
            ]);
            $invoice->unique_hash = Hashids::connection(Invoice::class)->encode($invoice->id);
            $invoice->save();

            CreateInvoice::createItems($invoice, $source->items->toArray());
            CreateInvoice::createTaxes($invoice, $source->taxes->toArray());
            $source->checkForEstimateConvertAction();

            return Invoice::with([
                'items.taxes',
                'items.fields',
                'customer',
                'taxes',
            ])->findOrFail($invoice->id);
        });
    }
}
