<?php

use App\Http\Controllers\V1\Admin\Payment\PaymentsController;
use App\Http\Requests\PaymentRequest;
use App\Mail\SendPaymentMail;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\User;
use Illuminate\Support\Facades\Artisan;
use Laravel\Sanctum\Sanctum;

use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;
use function Pest\Laravel\putJson;

beforeEach(function () {
    Artisan::call('db:seed', ['--class' => 'DatabaseSeeder', '--force' => true]);
    Artisan::call('db:seed', ['--class' => 'DemoSeeder', '--force' => true]);

    $user = User::find(1);
    $this->withHeaders([
        'company' => $user->companies()->first()->id,
    ]);
    Sanctum::actingAs(
        $user,
        ['*']
    );
});

test('get payments', function () {
    $response = getJson('api/v1/payments?page=1');

    $response->assertOk();
});

test('get payment', function () {
    $payment = Payment::factory()->create();

    $response = getJson("api/v1/payments/{$payment->id}");

    $response->assertStatus(200);
});

test('create payment', function () {
    $invoice = Invoice::factory()->create([
        'due_amount' => 100,
        'exchange_rate' => 1
    ]);

    $payment = Payment::factory()->raw([
        'use_custom_number' => true,
        'invoice_id' => $invoice->id,
        'payment_number' => "PAY-000001",
        'amount' => $invoice->due_amount,
        'exchange_rate' => 1
    ]);

    $response = postJson('api/v1/payments', $payment);

    $response->assertCreated();

    $this->assertDatabaseHas('payments', [
        'payment_number' => $payment['payment_number'],
        'customer_id' => $payment['customer_id'],
        'amount' => $payment['amount'],
        'company_id' => $payment['company_id'],
    ]);
});

test('store validates using a form request', function () {
    $this->assertActionUsesFormRequest(
        PaymentsController::class,
        'store',
        PaymentRequest::class
    );
});

test('update payment', function () {
    $invoice = Invoice::factory()->create();

    $payment = Payment::factory()->create([
        'payment_date' => '1988-08-18',
        'invoice_id' => $invoice->id,
        'exchange_rate' => 1
    ]);

    $payment2 = Payment::factory()->raw([
        'invoice_id' => $invoice->id,
        'exchange_rate' => 1
    ]);

    putJson("api/v1/payments/{$payment->id}", $payment2)
        ->assertOk();

    $this->assertDatabaseHas('payments', [
        'id' => $payment->id,
        'payment_number' => $payment2['payment_number'],
        'customer_id' => $payment2['customer_id'],
        'amount' => $payment2['amount'],
    ]);
});

test('update payment preserves invoice when invoice_id is omitted', function () {
    $invoice = Invoice::factory()->create([
        'due_amount' => 100,
        'exchange_rate' => 1,
    ]);
    $payment = Payment::factory()->create([
        'invoice_id' => $invoice->id,
        'customer_id' => $invoice->customer_id,
        'company_id' => $invoice->company_id,
        'amount' => 25,
        'exchange_rate' => 1,
    ]);

    $payload = Payment::factory()->raw([
        'payment_number' => 'PAY-OMITTED-INVOICE',
        'customer_id' => $payment->customer_id,
        'payment_method_id' => $payment->payment_method_id,
        'amount' => $payment->amount,
        'exchange_rate' => 1,
    ]);
    unset($payload['invoice_id']);

    putJson("api/v1/payments/{$payment->id}", $payload)->assertOk();

    $this->assertDatabaseHas('payments', [
        'id' => $payment->id,
        'invoice_id' => $invoice->id,
    ]);
});

test('update validates using a form request', function () {
    $this->assertActionUsesFormRequest(
        PaymentsController::class,
        'update',
        PaymentRequest::class
    );
});

test('search payments', function () {
    $filters = [
        'page' => 1,
        'limit' => 15,
        'search' => 'doe',
        'payment_number' => 'PAY-000001',
        'payment_mode' => 'OTHER',
    ];

    $queryString = http_build_query($filters, '', '&');

    $response = getJson('api/v1/payments?'.$queryString);

    $response->assertOk();
});

test('send payment to customer', function () {
    Mail::fake();

    $payment = Payment::factory()->create();

    $data = [
        'subject' => 'test',
        'body' => 'test',
        'from' => 'john@example.com',
        'to' => 'doe@example.com',
    ];

    $response = postJson("api/v1/payments/{$payment->id}/send", $data);

    $response->assertJson([
        'success' => true,
    ]);

    Mail::assertSent(SendPaymentMail::class);
});

test('delete payment', function () {
    $payments = Payment::factory()->count(5)->create();

    $ids = $payments->pluck('id');

    $data = [
        'ids' => $ids,
    ];

    $response = postJson('api/v1/payments/delete', $data);

    $response->assertJson([
        'success' => true,
    ]);
});

test('create payment without invoice', function () {
    $payment = Payment::factory()->raw([
        'use_custom_number' => true,
        'payment_number' => "PAY-000001",
        'exchange_rate' => 1
    ]);

    postJson('api/v1/payments', $payment)->assertCreated();

    $this->assertDatabaseHas('payments', [
        'payment_number' => $payment['payment_number'],
        'customer_id' => $payment['customer_id'],
        'amount' => $payment['amount'],
        'company_id' => $payment['company_id'],
    ]);
});

test('create payment with invoice', function () {
    $payment = Payment::factory()->raw([
        'payment_number' => "PAY-000001",
    ]);

    $invoice = Invoice::factory()->create();

    $payment = Payment::factory()->raw([
        'use_custom_number' => true,
        'invoice_id' => $invoice->id,
        'amount' => $invoice->due_amount,
        'exchange_rate' => 1
    ]);

    postJson('api/v1/payments', $payment)->assertCreated();

    $this->assertDatabaseHas('payments', [
        'payment_number' => $payment['payment_number'],
        'customer_id' => $payment['customer_id'],
        'invoice_id' => $payment['invoice_id'],
        'amount' => $payment['amount'],
        'company_id' => $payment['company_id'],
    ]);
});

test('create payment with partially paid', function () {
    $invoice = Invoice::factory()->create([
        'sub_total' => 100,
        'total' => 100,
        'due_amount' => 100,
        'exchange_rate' => 1,
        'base_discount_val' => 100,
        'base_sub_total' => 100,
        'base_total' => 100,
        'base_tax' => 100,
        'base_due_amount' => 100,
    ]);

    $payment = Payment::factory()->raw([
        'use_custom_number' => true,
        'invoice_id' => $invoice->id,
        'customer_id' => $invoice->customer_id,
        'exchange_rate' => $invoice->exchange_rate,
        'amount' => 100,
        'currency_id' => $invoice->currency_id
    ]);

    $response = postJson("api/v1/payments", $payment)->assertCreated();

    $this->assertDatabaseHas('payments', [
        'payment_number' => $payment['payment_number'],
        'customer_id' => (string)$payment['customer_id'],
        'amount' => (string)$payment['amount'],
    ]);

    $this->assertDatabaseHas('invoices', [
        'id' => $invoice['id'],
        'invoice_number' => $response['data']['invoice']['invoice_number'],
        'total' => $response['data']['invoice']['total'],
        'customer_id' => $response['data']['invoice']['customer_id'],
        'exchange_rate' => $response['data']['invoice']['exchange_rate'],
        'base_total' => $response['data']['invoice']['base_total'],
        'paid_status' => $response['data']['invoice']['paid_status'],
    ]);
});

// [cftg-3][1.4] Red before fix (base bff507c7): payments currently persist foreign ids.
test('payment create rejects foreign custom-field ids with zero surviving rows', function () {
    $company = \App\Models\User::find(1)->companies()->first();
    $foreign = \App\Models\Company::create([
        'name' => 'CFTG Foreign Pay Co', 'owner_id' => \App\Models\User::find(1)->id,
        'slug' => 'cftg-foreign-pay', 'unique_hash' => 'cftg-foreign-pay-hash',
    ]);
    $foreignField = \App\Models\CustomField::factory()->create(['company_id' => $foreign->id, 'model_type' => 'Payment', 'type' => 'Input']);
    $ownField = \App\Models\CustomField::factory()->create(['company_id' => $company->id, 'model_type' => 'Payment', 'type' => 'Input']);
    $invoice = \App\Models\Invoice::factory()->create(['company_id' => $company->id, 'due_amount' => 100, 'exchange_rate' => 1]);

    $payment = \App\Models\Payment::factory()->raw([
        'use_custom_number' => true, 'invoice_id' => $invoice->id, 'payment_number' => 'CFTG-PAY-REJECT',
        'amount' => 50, 'exchange_rate' => 1,
        'customFields' => [['id' => $ownField->id, 'value' => 'own'], ['id' => $foreignField->id, 'value' => 'foreign']],
    ]);

    $this->postJson('api/v1/payments', $payment)
        ->assertUnprocessable()
        ->assertJsonValidationErrors('customFields');

    expect(\App\Models\CustomFieldValue::whereIn('custom_field_id', [$ownField->id, $foreignField->id])->exists())->toBeFalse()
        ->and(\App\Models\Payment::where('payment_number', 'CFTG-PAY-REJECT')->exists())->toBeFalse();
});

test('payment updateCustomFields rejects foreign id and still saves own id', function () {
    $company = \App\Models\User::find(1)->companies()->first();
    $foreign = \App\Models\Company::create([
        'name' => 'CFTG Foreign PayUpd Co', 'owner_id' => \App\Models\User::find(1)->id,
        'slug' => 'cftg-foreign-payupd', 'unique_hash' => 'cftg-foreign-payupd-hash',
    ]);
    $foreignField = \App\Models\CustomField::factory()->create(['company_id' => $foreign->id, 'model_type' => 'Payment', 'type' => 'Input']);
    $ownField = \App\Models\CustomField::factory()->create(['company_id' => $company->id, 'model_type' => 'Payment', 'type' => 'Input']);
    $payment = \App\Models\Payment::factory()->create(['company_id' => $company->id, 'exchange_rate' => 1]);

    $thrown = null;

    try {
        $payment->updateCustomFields([['id' => $foreignField->id, 'value' => 'z']]);
    } catch (\Illuminate\Validation\ValidationException $e) {
        $thrown = $e;
    }

    expect($thrown)->not->toBeNull()
        ->and(\App\Models\CustomFieldValue::where('custom_field_id', $foreignField->id)->exists())->toBeFalse();

    $payment->updateCustomFields([['id' => $ownField->id, 'value' => 'valid own']]);
    expect(\App\Models\CustomFieldValue::where('custom_field_id', $ownField->id)->exists())->toBeTrue();
});
