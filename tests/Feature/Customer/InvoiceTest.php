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

test('customer invoice history remains paginated for an all limit request', function () {
    $customer = Auth::guard('customer')->user();

    Invoice::factory()->sent()->count(11)->create([
        'company_id' => $customer->company_id,
        'customer_id' => $customer->id,
    ]);

    $response = getJson("api/v1/{$customer->company->slug}/customer/invoices?limit=all&page=1")
        ->assertOk();

    expect($response->json('data'))->toHaveCount(10)
        ->and($response->json('meta.last_page'))->toBeGreaterThan(1);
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
