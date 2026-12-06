<?php

namespace Tests\Feature\Customer;

use App\Models\Customer;
use App\Models\EmailLog;
use App\Models\Estimate;
use App\Models\Invoice;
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

test('get customer invoices', function () {
    $customer = Auth::guard('customer')->user();

    getJson("api/v1/{$customer->company->slug}/customer/invoices?page=1")->assertOk();
});

test('get customer invoices with multiple non-draft records loads without lazy loading violation', function () {
    $customer = Auth::guard('customer')->user();
    Invoice::factory()->count(3)->create([
        'customer_id' => $customer->id,
        'company_id' => $customer->company_id,
        'status' => 'SENT',
    ]);

    $response = getJson("api/v1/{$customer->company->slug}/customer/invoices?page=1");
    $response->assertOk()
        ->assertJsonCount(3, 'data');
    expect($response->json('data.0.company'))->not->toBeNull();
    expect($response->json('data.0.currency'))->not->toBeNull();
});

test('get customer invoice', function () {
    $customer = Auth::guard('customer')->user();

    $invoice = Invoice::factory()->create([
        'customer_id' => $customer->id
    ]);

    getJson("/api/v1/{$customer->company->slug}/customer/invoices/{$invoice->id}")->assertOk();

    $this->assertDatabaseHas('invoices', [
        'template_name' => $invoice['template_name'],
        'invoice_number' => $invoice['invoice_number'],
        'sub_total' => $invoice['sub_total'],
        'discount' => $invoice['discount'],
        'customer_id' => $invoice['customer_id'],
        'total' => $invoice['total'],
        'tax' => $invoice['tax'],
    ]);
});

test('rejects an estimate token on the invoice endpoint', function () {
    $invoice = Invoice::factory()->create([
        'customer_id' => Auth::guard('customer')->id(),
    ]);

    $emailLog = EmailLog::factory()->create([
        'mailable_type' => Estimate::class,
        'mailable_id' => $invoice->id,
        'token' => 'estimate-token-for-invoice',
    ]);

    getJson("/customer/invoices/{$emailLog->token}")->assertForbidden();
});

test('public invoice link endpoint loads required relations without strict mode violations', function () {
    $customer = Customer::factory()->create();
    $invoice = Invoice::factory()->create([
        'customer_id' => $customer->id,
        'company_id' => $customer->company_id,
        'notes' => null,
    ]);

    $emailLog = EmailLog::factory()->create([
        'mailable_type' => Invoice::class,
        'mailable_id' => $invoice->id,
        'token' => 'valid-public-invoice-token',
    ]);

    $response = getJson("/customer/invoices/{$emailLog->token}")
        ->assertOk();

    expect($response->json('data.company'))->not->toBeNull();
    expect($response->json('data.customer'))->not->toBeNull();
    expect($response->json('data.currency'))->not->toBeNull();
});

test('get customer invoices with multiple distinct tax types loads without lazy loading violation', function () {
    $customer = Auth::guard('customer')->user();
    $taxType1 = \App\Models\TaxType::factory()->create(['company_id' => $customer->company_id]);
    $taxType2 = \App\Models\TaxType::factory()->create(['company_id' => $customer->company_id]);

    $invoice1 = Invoice::factory()->create([
        'customer_id' => $customer->id,
        'company_id' => $customer->company_id,
        'status' => 'SENT',
    ]);
    \App\Models\Tax::factory()->create([
        'invoice_id' => $invoice1->id,
        'tax_type_id' => $taxType1->id,
        'company_id' => $customer->company_id,
    ]);

    $invoice2 = Invoice::factory()->create([
        'customer_id' => $customer->id,
        'company_id' => $customer->company_id,
        'status' => 'SENT',
    ]);
    \App\Models\Tax::factory()->create([
        'invoice_id' => $invoice2->id,
        'tax_type_id' => $taxType2->id,
        'company_id' => $customer->company_id,
    ]);

    $response = getJson("api/v1/{$customer->company->slug}/customer/invoices?page=1");
    $response->assertOk();
});

test('customer invoice detail uses isolated audience key, hits cache, and blocks horizontal and cross-company idor before cache lookup', function () {
    $customer = Auth::guard('customer')->user();
    $invoice = Invoice::factory()->create([
        'customer_id' => $customer->id,
        'company_id' => $customer->company_id,
        'notes' => 'Customer visible note',
    ]);

    $adminKey = Invoice::detailCacheKey('admin', $customer->company_id, $invoice->id);
    $customerKey = Invoice::detailCacheKey('customer', $customer->company_id, $invoice->id);
    \Illuminate\Support\Facades\Cache::forget($adminKey);
    \Illuminate\Support\Facades\Cache::forget($customerKey);

    // Pre-warm admin key with admin-only field to verify customer endpoint never reads admin entry.
    \Illuminate\Support\Facades\Cache::put($adminKey, ['id' => $invoice->id, 'allow_edit' => true, 'notes' => 'Admin cached note'], 900);

    $first = getJson("/api/v1/{$customer->company->slug}/customer/invoices/{$invoice->id}")->assertOk();
    expect($first->json('data.notes'))->toBe('Customer visible note')
        ->and($first->json('data'))->not->toHaveKey('allow_edit')
        ->and(\Illuminate\Support\Facades\Cache::get($customerKey))->toBeArray();

    // Direct DB mutation proves second customer read uses customer cache.
    \Illuminate\Support\Facades\DB::table('invoices')
        ->where('id', $invoice->id)
        ->update(['notes' => 'Direct DB change']);

    $cached = getJson("/api/v1/{$customer->company->slug}/customer/invoices/{$invoice->id}")->assertOk();
    expect($cached->json('data.notes'))->toBe('Customer visible note');

    // Horizontal IDOR: another customer in the SAME company gets 404 without reading warm cache.
    $otherCustomerInSameCompany = Customer::factory()->create([
        'company_id' => $customer->company_id,
        'enable_portal' => true,
    ]);
    Sanctum::actingAs($otherCustomerInSameCompany, ['*'], 'customer');

    getJson("/api/v1/{$customer->company->slug}/customer/invoices/{$invoice->id}")
        ->assertNotFound();

    // Cross-company access: customer in Company A requesting Company B slug gets 403.
    $companyB = \App\Models\Company::create([
        'name' => 'Company B',
        'owner_id' => 1,
        'slug' => 'company-b-cust-inv',
        'unique_hash' => 'company-b-cust-inv-hash',
    ]);
    Sanctum::actingAs($customer, ['*'], 'customer');

    getJson("/api/v1/{$companyB->slug}/customer/invoices/{$invoice->id}")
        ->assertForbidden();
});
