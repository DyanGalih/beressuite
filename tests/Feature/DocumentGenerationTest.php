<?php

use App\Models\Address;
use App\Models\Company;
use App\Models\CustomField;
use App\Models\Estimate;
use App\Models\EstimateItem;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\Item;
use App\Models\Payment;
use App\Models\User;
use Illuminate\Support\Facades\Artisan;

beforeEach(function () {
    Artisan::call('db:seed', ['--class' => 'DatabaseSeeder', '--force' => true]);
    Artisan::call('db:seed', ['--class' => 'DemoSeeder', '--force' => true]);
    request()->merge(['preview' => true]);
});

test('invoice previews retain company, customer, line item, and total content', function () {
    $invoice = Invoice::factory()->create([
        'invoice_number' => 'INV-PDF-TEST',
        'sub_total' => 1234,
        'total' => 1234,
        'discount' => 0,
        'tax' => 0,
        'tax_per_item' => 'NO',
    ]);
    $invoice->company->update(['name' => 'PDF Company']);
    $invoice->customer->update(['name' => 'PDF Customer']);
    $invoice->load('company', 'customer');
    Address::factory()->create([
        'customer_id' => $invoice->customer_id,
        'company_id' => $invoice->company_id,
        'type' => Address::BILLING_TYPE,
        'name' => $invoice->customer->name,
    ]);
    $item = Item::factory()->create([
        'name' => 'PDF invoice line item',
        'price' => 1234,
    ]);

    InvoiceItem::factory()->create([
        'invoice_id' => $invoice->id,
        'item_id' => $item->id,
        'name' => $item->name,
        'description' => 'PDF invoice description',
        'price' => 1234,
        'quantity' => 1,
        'discount' => 0,
        'discount_val' => 0,
        'tax' => 0,
        'total' => 1234,
        'company_id' => $invoice->company_id,
    ]);

    $html = (string) $invoice->getPDFData(true);

    expect($html)
        ->toContain($invoice->company->name)
        ->toContain($invoice->customer->name)
        ->toContain('PDF invoice line item')
        ->toContain('12.34');
});

test('estimate previews retain company, customer, line item, and total content', function () {
    $estimate = Estimate::factory()->create([
        'estimate_number' => 'EST-PDF-TEST',
        'sub_total' => 1234,
        'total' => 1234,
        'discount' => 0,
        'tax' => 0,
        'tax_per_item' => 'NO',
    ]);
    $estimate->company->update(['name' => 'PDF Company']);
    $estimate->customer->update(['name' => 'PDF Customer']);
    $estimate->load('company', 'customer');
    Address::factory()->create([
        'customer_id' => $estimate->customer_id,
        'company_id' => $estimate->company_id,
        'type' => Address::BILLING_TYPE,
        'name' => $estimate->customer->name,
    ]);
    $item = Item::factory()->create([
        'name' => 'PDF estimate line item',
        'price' => 1234,
    ]);

    EstimateItem::factory()->create([
        'estimate_id' => $estimate->id,
        'item_id' => $item->id,
        'name' => $item->name,
        'description' => 'PDF estimate description',
        'price' => 1234,
        'quantity' => 1,
        'discount' => 0,
        'discount_val' => 0,
        'tax' => 0,
        'total' => 1234,
        'company_id' => $estimate->company_id,
    ]);

    $html = (string) $estimate->getPDFData(true);

    expect($html)
        ->toContain($estimate->company->name)
        ->toContain($estimate->customer->name)
        ->toContain('PDF estimate line item')
        ->toContain('12.34');
});

test('invoice and estimate previews do not render foreign company item custom fields', function () {
    $foreignCompany = Company::factory()->create([
        'owner_id' => User::find(1)->id,
    ]);
    $foreignField = CustomField::factory()->create([
        'company_id' => $foreignCompany->id,
        'model_type' => 'Item',
        'label' => 'Foreign-only PDF field',
        'slug' => 'CUSTOM_ITEM_FOREIGN_ONLY_PDF_FIELD',
        'type' => 'Input',
    ]);

    $invoice = Invoice::factory()->create();
    $estimate = Estimate::factory()->create();

    expect((string) $invoice->getPDFData(true))
        ->not->toContain($foreignField->label)
        ->and((string) $estimate->getPDFData(true))
        ->not->toContain($foreignField->label);
});

test('payment previews retain company, customer, and total content', function () {
    $payment = Payment::factory()->create(['amount' => 1234]);
    $invoice = Invoice::factory()->create([
        'company_id' => $payment->company_id,
        'customer_id' => $payment->customer_id,
    ]);
    $payment->update(['invoice_id' => $invoice->id]);
    $payment->paymentMethod->update(['name' => 'PDF payment method']);
    $invoice->update(['invoice_number' => 'PDF invoice number']);
    $payment->company->update(['name' => 'PDF Company']);
    $payment->customer->update(['name' => 'PDF Customer']);
    $payment->load('company', 'customer');
    Address::factory()->create([
        'customer_id' => $payment->customer_id,
        'company_id' => $payment->company_id,
        'type' => Address::BILLING_TYPE,
        'name' => $payment->customer->name,
    ]);

    $html = (string) $payment->getPDFData(true);

    expect($html)
        ->toContain($payment->company->name)
        ->toContain($payment->customer->name)
        ->toContain('PDF payment method')
        ->toContain('PDF invoice number')
        ->toContain('12.34');
});
