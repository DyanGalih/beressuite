<?php

namespace App\Actions\RecurringInvoice;

use App\Actions\Action;
use App\Actions\Invoice\CreateInvoice as CreateInvoiceAction;
use App\Models\Company;
use App\Models\CompanySetting;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\RecurringInvoice;
use App\Services\SerialNumberFormatter;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Vinkla\Hashids\Facades\Hashids;

class CreateInvoice implements Action
{
    public function __invoke(RecurringInvoice $recurringInvoice): void
    {
        DB::transaction(function () use ($recurringInvoice): void {
            $serial = (new SerialNumberFormatter())
                ->setModel(new Invoice())
                ->setCompany($recurringInvoice->company_id)
                ->setCustomer($recurringInvoice->customer_id)
                ->setNextNumbers();

            $days = CompanySetting::getSetting('invoice_due_date_days', $recurringInvoice->company_id);

            if (! $days || $days == 'null') {
                $days = 7;
            }

            $newInvoice['creator_id'] = $recurringInvoice->creator_id;
            $newInvoice['invoice_date'] = Carbon::today()->format('Y-m-d');
            $newInvoice['due_date'] = Carbon::today()->addDays((int) $days)->format('Y-m-d');
            $newInvoice['status'] = Invoice::STATUS_DRAFT;
            $newInvoice['company_id'] = $recurringInvoice->company_id;
            $newInvoice['paid_status'] = Invoice::STATUS_UNPAID;
            $newInvoice['sub_total'] = $recurringInvoice->sub_total;
            $newInvoice['tax_per_item'] = $recurringInvoice->tax_per_item;
            $newInvoice['discount_per_item'] = $recurringInvoice->discount_per_item;
            $newInvoice['tax'] = $recurringInvoice->tax;
            $newInvoice['total'] = $recurringInvoice->total;
            $newInvoice['customer_id'] = $recurringInvoice->customer_id;
            $newInvoice['currency_id'] = Customer::find($recurringInvoice->customer_id)->currency_id;
            $newInvoice['template_name'] = $recurringInvoice->template_name;
            $newInvoice['due_amount'] = $recurringInvoice->total;
            $newInvoice['recurring_invoice_id'] = $recurringInvoice->id;
            $newInvoice['discount_val'] = $recurringInvoice->discount_val;
            $newInvoice['discount'] = $recurringInvoice->discount;
            $newInvoice['discount_type'] = $recurringInvoice->discount_type;
            $newInvoice['notes'] = $recurringInvoice->notes;
            $newInvoice['exchange_rate'] = $recurringInvoice->exchange_rate;
            $newInvoice['sales_tax_type'] = $recurringInvoice->sales_tax_type;
            $newInvoice['sales_tax_address_type'] = $recurringInvoice->sales_tax_address_type;
            $newInvoice['invoice_number'] = $serial->getNextNumber();
            $newInvoice['sequence_number'] = $serial->nextSequenceNumber;
            $newInvoice['customer_sequence_number'] = $serial->nextCustomerSequenceNumber;
            $newInvoice['base_due_amount'] = $recurringInvoice->exchange_rate * $recurringInvoice->due_amount;
            $newInvoice['base_discount_val'] = $recurringInvoice->exchange_rate * $recurringInvoice->discount_val;
            $newInvoice['base_sub_total'] = $recurringInvoice->exchange_rate * $recurringInvoice->sub_total;
            $newInvoice['base_tax'] = $recurringInvoice->exchange_rate * $recurringInvoice->tax;
            $newInvoice['base_total'] = $recurringInvoice->exchange_rate * $recurringInvoice->total;
            $invoice = Invoice::create($newInvoice);
            $invoice->unique_hash = Hashids::connection(Invoice::class)->encode($invoice->id);
            $invoice->save();

            $recurringInvoice->loadMissing(['items.taxes', 'taxes', 'fields', 'customer']);
            CreateInvoiceAction::createItems($invoice, $recurringInvoice->items->toArray());

            if ($recurringInvoice->taxes->isNotEmpty()) {
                CreateInvoiceAction::createTaxes($invoice, $recurringInvoice->taxes->toArray());
            }

            if ($recurringInvoice->fields->isNotEmpty()) {
                $customField = [];

                foreach ($recurringInvoice->fields as $data) {
                    $customField[] = [
                        'id' => $data->custom_field_id,
                        'value' => $data->defaultAnswer,
                    ];
                }

                $invoice->addCustomFields($customField);
            }

            if ($recurringInvoice->send_automatically == true) {
                $invoice->loadMissing('customer');

                $data = [
                    'body' => CompanySetting::getSetting('invoice_mail_body', $recurringInvoice->company_id),
                    'from' => config('mail.from.address'),
                    'to' => $recurringInvoice->customer?->email,
                    'subject' => 'New Invoice',
                    'invoice' => $invoice->toArray(),
                    'customer' => $invoice->customer?->toArray() ?? [],
                    'company' => Company::find($invoice->company_id),
                ];

                app(\App\Actions\Invoice\SendInvoice::class)($invoice, $data);
            }
        });
    }
}
