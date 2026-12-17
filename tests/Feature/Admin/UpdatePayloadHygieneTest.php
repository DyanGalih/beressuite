<?php

use App\Actions\Invoice\UpdateInvoice;
use App\Actions\Payment\UpdatePayment;
use App\Data\Invoice\InvoiceData;
use App\Data\Payment\PaymentData;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\PaymentMethod;
use App\Models\User;
use Illuminate\Support\Facades\Artisan;
use Laravel\Sanctum\Sanctum;

beforeEach(function () {
    Artisan::call('db:seed', ['--class' => 'DatabaseSeeder', '--force' => true]);
    Artisan::call('db:seed', ['--class' => 'DemoSeeder', '--force' => true]);

    $user = User::find(1);
    $this->company = $user->companies()->first();
    $this->withHeaders(['company' => $this->company->id]);
    Sanctum::actingAs($user, ['*']);
});

test('payment update drops transfer-only payload keys', function () {
    $paymentMethod = PaymentMethod::factory()->create(['company_id' => $this->company->id]);
    $payment = Payment::factory()->create([
        'company_id' => $this->company->id,
        'payment_method_id' => $paymentMethod->id,
        'invoice_id' => null,
    ]);

    $data = new PaymentData(
        customer_id: $payment->customer_id,
        payment_date: now()->format('Y-m-d'),
        amount: (float) $payment->amount,
        payment_method_id: $paymentMethod->id,
        payment_number: $payment->payment_number,
        invoice_id: null,
        rawPayload: [
            'customFields' => [],
            'use_custom_number' => true,
            'subject' => 'leak',
            'body' => 'leak',
            'send' => true,
            'invoiceSend' => true,
        ],
    );

    $updated = (new UpdatePayment())($payment, $data, $this->company->id);

    expect($updated->id)->toBe($payment->id);
});

test('invoice update drops transfer-only payload keys', function () {
    $invoice = Invoice::factory()->create([
        'company_id' => $this->company->id,
        'total' => 100,
        'due_amount' => 100,
        'exchange_rate' => 1,
    ]);

    $data = new InvoiceData(
        customer_id: $invoice->customer_id,
        invoice_date: now()->format('Y-m-d'),
        template_name: $invoice->template_name ?? 'default',
        sub_total: 100,
        total: 100,
        tax: 0,
        discount: 0,
        discount_val: 0,
        items: [],
        taxes: [],
        customFields: [],
        rawPayload: [
            'customFields' => [],
            'invoiceSend' => true,
            'send' => true,
            'subject' => 'leak',
            'body' => 'leak',
            'use_custom_number' => true,
            'exchange_rate' => 1,
            'currency_id' => $invoice->currency_id,
            'customer_id' => $invoice->customer_id,
        ],
    );

    $updated = (new UpdateInvoice())($invoice, $data, $this->company->id);

    expect($updated)->toBeInstanceOf(Invoice::class)
        ->and($updated->id)->toBe($invoice->id);
});
