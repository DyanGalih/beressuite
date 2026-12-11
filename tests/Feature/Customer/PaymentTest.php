<?php

namespace Tests\Feature\Customer;

use App\Models\Customer;
use App\Models\EmailLog;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\PaymentMethod;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;
use Laravel\Sanctum\Sanctum;

use function Pest\Laravel\getJson;

beforeEach(function () {
    Artisan::call('db:seed', ['--class' => 'DatabaseSeeder', '--force' => true]);
    Artisan::call('db:seed', ['--class' => 'DemoSeeder', '--force' => true]);
    config()->set('cache.detail_store', 'array');

    $customer = Customer::factory()->create();

    Sanctum::actingAs(
        $customer,
        ['*'],
        'customer'
    );
});

test('get customer payments', function () {
    $customer = Auth::guard('customer')->user();

    getJson("api/v1/{$customer->company->slug}/customer/payments?page=1")->assertOk();
});

test('get customer payments with multiple records loads without lazy loading violation', function () {
    $customer = Auth::guard('customer')->user();
    Payment::factory()->count(3)->create([
        'customer_id' => $customer->id,
        'company_id' => $customer->company_id,
    ]);

    $response = getJson("api/v1/{$customer->company->slug}/customer/payments?page=1");
    $response->assertOk()
        ->assertJsonCount(3, 'data');
    expect($response->json('data.0.company'))->not->toBeNull();
    expect($response->json('data.0.currency'))->not->toBeNull();
});

test('get customer payments with multiple distinct transactions loads without lazy loading violation under strict mode', function () {
    $customer = Auth::guard('customer')->user();

    $invoice1 = \App\Models\Invoice::factory()->create([
        'customer_id' => $customer->id,
        'company_id' => $customer->company_id,
    ]);
    $invoice2 = \App\Models\Invoice::factory()->create([
        'customer_id' => $customer->id,
        'company_id' => $customer->company_id,
    ]);

    $tx1 = \App\Models\Transaction::create([
        'company_id' => $customer->company_id,
        'invoice_id' => $invoice1->id,
        'type' => 'Payment',
        'status' => 'SUCCESS',
        'transaction_date' => now(),
    ]);
    $tx2 = \App\Models\Transaction::create([
        'company_id' => $customer->company_id,
        'invoice_id' => $invoice2->id,
        'type' => 'Payment',
        'status' => 'SUCCESS',
        'transaction_date' => now(),
    ]);

    Payment::factory()->create([
        'customer_id' => $customer->id,
        'company_id' => $customer->company_id,
        'invoice_id' => $invoice1->id,
        'transaction_id' => $tx1->id,
    ]);
    Payment::factory()->create([
        'customer_id' => $customer->id,
        'company_id' => $customer->company_id,
        'invoice_id' => $invoice2->id,
        'transaction_id' => $tx2->id,
    ]);

    $response = getJson("api/v1/{$customer->company->slug}/customer/payments?page=1");
    $response->assertOk()
        ->assertJsonCount(2, 'data');
    expect($response->json('data.0.transaction'))->not->toBeNull();
    expect($response->json('data.1.transaction'))->not->toBeNull();
    expect($response->json('data.0.invoice.customer'))->not->toBeNull();
    expect($response->json('data.0.invoice.company'))->not->toBeNull();
});

test('get customer payment methods with multiple methods loads without lazy loading violation', function () {
    $customer = Auth::guard('customer')->user();

    $response = getJson("api/v1/{$customer->company->slug}/customer/payment-method");
    $response->assertOk();

    if (count($response->json('data')) > 0) {
        expect($response->json('data.0.company'))->not->toBeNull();
    }
});

test('customer payment method search reaches methods beyond the first page', function () {
    $customer = Auth::guard('customer')->user();
    PaymentMethod::factory()->count(100)->create([
        'company_id' => $customer->company_id,
        'type' => PaymentMethod::TYPE_GENERAL,
    ]);
    $target = PaymentMethod::factory()->create([
        'company_id' => $customer->company_id,
        'type' => PaymentMethod::TYPE_GENERAL,
        'name' => 'Older payment method',
    ]);

    $response = getJson(
        "api/v1/{$customer->company->slug}/customer/payment-method?search=Older%20payment&limit=100"
    );

    $response->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $target->id);
});

test('get customer payment', function () {
    $customer = Auth::guard('customer')->user();

    $payment = Payment::factory()->create([
        'customer_id' => $customer->id
    ]);

    getJson("/api/v1/{$customer->company->slug}/customer/payments/{$payment->id}")->assertOk();
});

test('rejects an invoice token on the payment endpoint', function () {
    $payment = Payment::factory()->create([
        'customer_id' => Auth::guard('customer')->id(),
    ]);

    $emailLog = EmailLog::factory()->create([
        'mailable_type' => Invoice::class,
        'mailable_id' => $payment->id,
        'token' => 'invoice-token-for-payment',
    ]);

    getJson("/customer/payments/{$emailLog->token}")->assertForbidden();
});

test('customer payment detail uses isolated audience key, hits cache, and blocks horizontal and cross-company idor before cache lookup', function () {
    $customer = Auth::guard('customer')->user();
    $payment = Payment::factory()->create([
        'customer_id' => $customer->id,
        'company_id' => $customer->company_id,
        'notes' => 'Customer payment note',
    ]);

    $adminKey = Payment::detailCacheKey('admin', $customer->company_id, $payment->id);
    $customerKey = Payment::detailCacheKey('customer', $customer->company_id, $payment->id);
    \Illuminate\Support\Facades\Cache::forget($adminKey);
    \Illuminate\Support\Facades\Cache::forget($customerKey);

    // Pre-warm admin cache entry with admin-only field to ensure audience isolation.
    \Illuminate\Support\Facades\Cache::put($adminKey, ['id' => $payment->id, 'sequence_number' => 'ADMIN-ONLY', 'notes' => 'Admin cached note'], 900);

    $first = getJson("/api/v1/{$customer->company->slug}/customer/payments/{$payment->id}")->assertOk();
    expect($first->json('data.notes'))->toBe('Customer payment note')
        ->and($first->json('data'))->not->toHaveKey('sequence_number')
        ->and(\Illuminate\Support\Facades\Cache::get($customerKey))->toBeArray();

    \Illuminate\Support\Facades\DB::table('payments')
        ->where('id', $payment->id)
        ->update(['notes' => 'Direct DB payment note']);

    $cached = getJson("/api/v1/{$customer->company->slug}/customer/payments/{$payment->id}")->assertOk();
    expect($cached->json('data.notes'))->toBe('Customer payment note');

    // Horizontal IDOR: another customer in the SAME company gets 404 without reading warm cache.
    $otherCustomerInSameCompany = Customer::factory()->create([
        'company_id' => $customer->company_id,
        'enable_portal' => true,
    ]);
    Sanctum::actingAs($otherCustomerInSameCompany, ['*'], 'customer');

    getJson("/api/v1/{$customer->company->slug}/customer/payments/{$payment->id}")
        ->assertNotFound();

    // Cross-company access: customer in Company A requesting Company B slug gets 403.
    $companyB = \App\Models\Company::create([
        'name' => 'Company B Pay Cust',
        'owner_id' => 1,
        'slug' => 'company-b-cust-pay',
        'unique_hash' => 'company-b-cust-pay-hash',
    ]);
    Sanctum::actingAs($customer, ['*'], 'customer');

    getJson("/api/v1/{$companyB->slug}/customer/payments/{$payment->id}")
        ->assertForbidden();
});
