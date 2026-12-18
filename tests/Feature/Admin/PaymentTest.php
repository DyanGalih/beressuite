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
    config()->set('cache.detail_store', 'array');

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

test('admin payment detail preserves relations under strict mode, hits cache, and rejects active-company mismatch before cache lookup', function () {
    $user = User::find(1);
    $companyA = $user->companies()->first();
    $companyB = \App\Models\Company::create([
        'name' => 'Company B Pay',
        'owner_id' => $user->id,
        'slug' => 'company-b-pay-cache',
        'unique_hash' => 'company-b-pay-cache-hash',
    ]);
    $user->companies()->attach($companyB->id);

    $invoice = Invoice::factory()->create(['company_id' => $companyA->id]);
    $paymentMethod = \App\Models\PaymentMethod::factory()->create(['company_id' => $companyA->id]);
    $customField = \App\Models\CustomField::factory()->create([
        'company_id' => $companyA->id,
        'model_type' => 'Payment',
    ]);

    $payment = Payment::factory()->create([
        'company_id' => $companyA->id,
        'invoice_id' => $invoice->id,
        'payment_method_id' => $paymentMethod->id,
        'notes' => 'Initial payment note',
    ]);
    $payment->fields()->create([
        'custom_field_id' => $customField->id,
        'company_id' => $companyA->id,
        'type' => 'string',
        'string_answer' => 'Ref #123',
    ]);

    $adminPaymentKey = Payment::detailCacheKey('admin', $companyA->id, $payment->id);
    \Illuminate\Support\Facades\Cache::forget($adminPaymentKey);

    $first = getJson("api/v1/payments/{$payment->id}")->assertOk();
    expect($first->json('data.notes'))->toBe('Initial payment note')
        ->and($first->json('data.customer'))->toBeArray()
        ->and($first->json('data.invoice.id'))->toBe($invoice->id)
        ->and($first->json('data.payment_method.id'))->toBe($paymentMethod->id)
        ->and($first->json('data.company.id'))->toBe($companyA->id)
        ->and($first->json('data.currency'))->toBeArray()
        ->and($first->json('data.fields.0.string_answer'))->toBe('Ref #123')
        ->and(\Illuminate\Support\Facades\Cache::get($adminPaymentKey))->toBeArray();

    // Verify emailed payment link JSON endpoint preserves relations under strict mode.
    $emailLog = \App\Models\EmailLog::factory()->create([
        'mailable_type' => Payment::class,
        'mailable_id' => $payment->id,
        'token' => 'public-payment-strict-token',
    ]);
    $publicResp = getJson("/customer/payments/{$emailLog->token}")->assertOk();
    expect($publicResp->json('data.invoice.id'))->toBe($invoice->id)
        ->and($publicResp->json('data.customer'))->toBeArray()
        ->and($publicResp->json('data.company.id'))->toBe($companyA->id);

    // Direct DB write proves second Admin read hits cache.
    \Illuminate\Support\Facades\DB::table('payments')
        ->where('id', $payment->id)
        ->update(['notes' => 'Direct DB payment note']);

    $cached = getJson("api/v1/payments/{$payment->id}")->assertOk();
    expect($cached->json('data.notes'))->toBe('Initial payment note');

    // Multi-company active-header mismatch (403) and unauthorized outsider (403) do not read warm cache.
    $this->withHeaders(['company' => $companyB->id])
        ->getJson("api/v1/payments/{$payment->id}")
        ->assertForbidden();

    $outsider = User::factory()->create();
    $outsider->companies()->attach($companyB->id);
    Sanctum::actingAs($outsider, ['*']);

    $this->withHeaders(['company' => $companyB->id])
        ->getJson("api/v1/payments/{$payment->id}")
        ->assertForbidden();
});

test('payment and invoice detail caches flush bidirectionally across create, generatePayment, update, delete, and bulk mutators', function () {
    $user = User::find(1);
    $company = $user->companies()->first();
    $customer = \App\Models\Customer::factory()->create(['company_id' => $company->id]);

    $invoice1 = Invoice::factory()->create([
        'company_id' => $company->id,
        'customer_id' => $customer->id,
        'sub_total' => 500,
        'total' => 500,
        'due_amount' => 500,
        'exchange_rate' => 1,
    ]);
    $invoice2 = Invoice::factory()->create([
        'company_id' => $company->id,
        'customer_id' => $customer->id,
        'sub_total' => 500,
        'total' => 500,
        'due_amount' => 500,
        'exchange_rate' => 1,
    ]);

    $inv1AdminKey = Invoice::detailCacheKey('admin', $company->id, $invoice1->id);
    $inv1CustKey = Invoice::detailCacheKey('customer', $company->id, $invoice1->id);
    $inv2AdminKey = Invoice::detailCacheKey('admin', $company->id, $invoice2->id);
    $inv2CustKey = Invoice::detailCacheKey('customer', $company->id, $invoice2->id);

    // 1. CreatePayment flushes linked invoice's admin & customer caches.
    getJson("api/v1/invoices/{$invoice1->id}")->assertOk();
    \Illuminate\Support\Facades\Cache::put($inv1CustKey, ['id' => $invoice1->id], 900);

    $createPayload = Payment::factory()->raw([
        'company_id' => $company->id,
        'customer_id' => $customer->id,
        'invoice_id' => $invoice1->id,
        'amount' => 200,
        'exchange_rate' => 1,
        'payment_number' => 'PAY-CACHE-001',
    ]);
    $created = postJson('api/v1/payments', $createPayload)->assertSuccessful();
    $paymentId = $created->json('data.id');

    expect(\Illuminate\Support\Facades\Cache::get($inv1AdminKey))->toBeNull()
        ->and(\Illuminate\Support\Facades\Cache::get($inv1CustKey))->toBeNull();

    // 2. UpdatePayment moving from invoice1 -> invoice2 flushes payment AND both invoices.
    $payAdminKey = Payment::detailCacheKey('admin', $company->id, $paymentId);
    $payCustKey = Payment::detailCacheKey('customer', $company->id, $paymentId);

    getJson("api/v1/payments/{$paymentId}")->assertOk();
    getJson("api/v1/invoices/{$invoice1->id}")->assertOk();
    getJson("api/v1/invoices/{$invoice2->id}")->assertOk();
    \Illuminate\Support\Facades\Cache::put($payCustKey, ['id' => $paymentId], 900);
    \Illuminate\Support\Facades\Cache::put($inv1CustKey, ['id' => $invoice1->id], 900);
    \Illuminate\Support\Facades\Cache::put($inv2CustKey, ['id' => $invoice2->id], 900);

    $updatePayload = Payment::factory()->raw([
        'company_id' => $company->id,
        'customer_id' => $customer->id,
        'invoice_id' => $invoice2->id,
        'amount' => 200,
        'exchange_rate' => 1,
        'payment_number' => 'PAY-CACHE-001',
    ]);
    putJson("api/v1/payments/{$paymentId}", $updatePayload)->assertOk();

    expect(\Illuminate\Support\Facades\Cache::get($payAdminKey))->toBeNull()
        ->and(\Illuminate\Support\Facades\Cache::get($payCustKey))->toBeNull()
        ->and(\Illuminate\Support\Facades\Cache::get($inv1AdminKey))->toBeNull()
        ->and(\Illuminate\Support\Facades\Cache::get($inv1CustKey))->toBeNull()
        ->and(\Illuminate\Support\Facades\Cache::get($inv2AdminKey))->toBeNull()
        ->and(\Illuminate\Support\Facades\Cache::get($inv2CustKey))->toBeNull();

    // 3. DeletePayments enforces mandatory company scoping and flushes payment + invoice2.
    getJson("api/v1/payments/{$paymentId}")->assertOk();
    getJson("api/v1/invoices/{$invoice2->id}")->assertOk();

    $otherCompanyId = $company->id + 999;
    (new \App\Actions\Payment\DeletePayments())([$paymentId], $otherCompanyId);
    expect(Payment::find($paymentId))->not->toBeNull()
        ->and(\Illuminate\Support\Facades\Cache::get($payAdminKey))->toBeArray();

    postJson('api/v1/payments/delete', ['ids' => [$paymentId]])->assertOk();
    expect(Payment::find($paymentId))->toBeNull()
        ->and(\Illuminate\Support\Facades\Cache::get($payAdminKey))->toBeNull()
        ->and(\Illuminate\Support\Facades\Cache::get($inv2AdminKey))->toBeNull();

    // 4. Payment::generatePayment() flushes invoice2 cache.
    getJson("api/v1/invoices/{$invoice2->id}")->assertOk();
    \Illuminate\Support\Facades\Cache::put($inv2CustKey, ['id' => $invoice2->id], 900);
    $tx = \App\Models\Transaction::create([
        'company_id' => $company->id,
        'invoice_id' => $invoice2->id,
        'type' => 'Payment',
        'status' => 'SUCCESS',
        'transaction_date' => now(),
    ]);
    $generated = Payment::generatePayment($tx);
    expect(\Illuminate\Support\Facades\Cache::get($inv2AdminKey))->toBeNull()
        ->and(\Illuminate\Support\Facades\Cache::get($inv2CustKey))->toBeNull();

    // 5. Bulk mutators: User::deleteUsers and DeleteCustomers flush standalone payment cache.
    $creator = User::factory()->create();
    $standalonePayment = Payment::factory()->create([
        'company_id' => $company->id,
        'customer_id' => $customer->id,
        'invoice_id' => null,
        'creator_id' => $creator->id,
    ]);
    $standaloneKey = Payment::detailCacheKey('admin', $company->id, $standalonePayment->id);
    getJson("api/v1/payments/{$standalonePayment->id}")->assertOk();
    expect(\Illuminate\Support\Facades\Cache::get($standaloneKey))->toBeArray();

    User::deleteUsers([$creator->id]);
    expect(\Illuminate\Support\Facades\Cache::get($standaloneKey))->toBeNull();

    getJson("api/v1/payments/{$standalonePayment->id}")->assertOk();
    \App\Models\Payment::where('id', $generated->id)->delete();
    (new \App\Actions\Customer\DeleteCustomers())([$customer->id], $company->id);
    expect(\Illuminate\Support\Facades\Cache::get($standaloneKey))->toBeNull();

    // 6. DeleteCustomers with FK cascade enabled flushes invoice-linked payment caches captured pre-delete.
    \Illuminate\Support\Facades\DB::statement('PRAGMA foreign_keys = ON');
    $cascadeCustomer = \App\Models\Customer::factory()->create(['company_id' => $company->id]);
    $cascadeInvoice = Invoice::factory()->create([
        'company_id' => $company->id,
        'customer_id' => $cascadeCustomer->id,
    ]);
    $cascadePayment = Payment::factory()->create([
        'company_id' => $company->id,
        'customer_id' => $cascadeCustomer->id,
        'invoice_id' => $cascadeInvoice->id,
    ]);
    $cascadePayAdminKey = Payment::detailCacheKey('admin', $company->id, $cascadePayment->id);
    $cascadePayCustKey = Payment::detailCacheKey('customer', $company->id, $cascadePayment->id);
    getJson("api/v1/payments/{$cascadePayment->id}")->assertOk();
    \Illuminate\Support\Facades\Cache::put($cascadePayCustKey, ['id' => $cascadePayment->id], 900);
    expect(\Illuminate\Support\Facades\Cache::get($cascadePayAdminKey))->toBeArray();

    (new \App\Actions\Customer\DeleteCustomers())([$cascadeCustomer->id], $company->id);
    expect(\Illuminate\Support\Facades\Cache::get($cascadePayAdminKey))->toBeNull()
        ->and(\Illuminate\Support\Facades\Cache::get($cascadePayCustKey))->toBeNull();

    // 6b. Updating a PaymentMethod flushes associated payment detail caches.
    $methodCustomer = \App\Models\Customer::factory()->create(['company_id' => $company->id]);
    $method = \App\Models\PaymentMethod::factory()->create([
        'company_id' => $company->id,
        'name' => 'Original Method',
    ]);
    $methodPayment = Payment::factory()->create([
        'company_id' => $company->id,
        'customer_id' => $methodCustomer->id,
        'payment_method_id' => $method->id,
        'invoice_id' => null,
    ]);
    $methodPayAdminKey = Payment::detailCacheKey('admin', $company->id, $methodPayment->id);
    $methodPayCustKey = Payment::detailCacheKey('customer', $company->id, $methodPayment->id);
    getJson("api/v1/payments/{$methodPayment->id}")->assertOk();
    \Illuminate\Support\Facades\Cache::put($methodPayCustKey, ['id' => $methodPayment->id], 900);
    expect(\Illuminate\Support\Facades\Cache::get($methodPayAdminKey))->toBeArray();

    putJson("api/v1/payment-methods/{$method->id}", [
        'name' => 'Renamed Method',
    ])->assertOk();
    expect(\Illuminate\Support\Facades\Cache::get($methodPayAdminKey))->toBeNull()
        ->and(\Illuminate\Support\Facades\Cache::get($methodPayCustKey))->toBeNull();

    getJson("api/v1/payments/{$methodPayment->id}")->assertOk();
    \Illuminate\Support\Facades\Cache::put($methodPayCustKey, ['id' => $methodPayment->id], 900);
    expect(\Illuminate\Support\Facades\Cache::get($methodPayAdminKey))->toBeArray();
    $method->update(['name' => 'Directly Renamed Method']);
    expect(\Illuminate\Support\Facades\Cache::get($methodPayAdminKey))->toBeNull()
        ->and(\Illuminate\Support\Facades\Cache::get($methodPayCustKey))->toBeNull();

    // 7. Company::deleteCompany flushes company payments.
    $ephemeralCompany = \App\Models\Company::create([
        'name' => 'Ephemeral Pay Co',
        'owner_id' => $user->id,
        'slug' => 'ephemeral-pay-co',
        'unique_hash' => 'ephemeral-pay-co-hash',
    ]);
    $ephemeralPayment = Payment::factory()->create(['company_id' => $ephemeralCompany->id, 'invoice_id' => null]);
    $ephemeralPayKey = Payment::detailCacheKey('admin', $ephemeralCompany->id, $ephemeralPayment->id);
    \Illuminate\Support\Facades\Cache::put($ephemeralPayKey, ['id' => $ephemeralPayment->id], 900);
    $ephemeralCompany->deleteCompany($user);
    expect(\Illuminate\Support\Facades\Cache::get($ephemeralPayKey))->toBeNull();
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
