<?php

use App\Models\RecurringInvoice;
use Illuminate\Support\Facades\Artisan;

beforeEach(function () {
    Artisan::call('db:seed', ['--class' => 'DatabaseSeeder', '--force' => true]);
    Artisan::call('db:seed', ['--class' => 'DemoSeeder', '--force' => true]);
});

test('recurring invoice has many invoices', function () {
    $recurringInvoice = RecurringInvoice::factory()->hasInvoices(5)->create();

    $this->assertCount(5, $recurringInvoice->invoices);

    $this->assertTrue($recurringInvoice->invoices()->exists());
});

test('recurring invoice has many invoice items', function () {
    $recurringInvoice = RecurringInvoice::factory()->hasItems(5)->create();

    $this->assertCount(5, $recurringInvoice->items);

    $this->assertTrue($recurringInvoice->items()->exists());
});

test('recurring invoice has many taxes', function () {
    $recurringInvoice = RecurringInvoice::factory()->hasTaxes(5)->create();

    $this->assertCount(5, $recurringInvoice->taxes);

    $this->assertTrue($recurringInvoice->taxes()->exists());
});

test('recurring invoice belongs to customer', function () {
    $recurringInvoice = RecurringInvoice::factory()->forCustomer()->create();

    $this->assertTrue($recurringInvoice->customer()->exists());
});

test('recurring invoice generates invoice under strict mode with taxes and auto send', function () {
    \Illuminate\Support\Facades\Mail::fake();

    $recurringInvoice = RecurringInvoice::factory()
        ->hasItems(2)
        ->hasTaxes(2)
        ->forCustomer()
        ->create([
            'status' => 'ACTIVE',
            'starts_at' => \Carbon\Carbon::yesterday()->format('Y-m-d'),
            'limit_by' => 'COUNT',
            'limit_count' => 10,
            'send_automatically' => true,
        ]);

    $recurringInvoice->generateInvoice();

    $this->assertDatabaseHas('invoices', [
        'recurring_invoice_id' => $recurringInvoice->id,
    ]);
});
