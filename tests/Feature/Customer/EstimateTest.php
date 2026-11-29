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
use function Pest\Laravel\postJson;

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

test('get customer estimates', function () {
    $customer = Auth::guard('customer')->user();

    Estimate::factory()->count(2)->create([
        'customer_id' => $customer->id,
        'company_id' => $customer->company_id,
        'status' => Estimate::STATUS_SENT,
    ]);

    $response = getJson("api/v1/{$customer->company->slug}/customer/estimates?page=1")->assertOk();

    expect($response->json('data'))->toHaveCount(2)
        ->and($response->json('data.0.company.id'))->toBe($customer->company_id)
        ->and($response->json('data.0.currency'))->not->toBeNull();
});

test('get customer estimate', function () {
    $customer = Auth::guard('customer')->user();

    $estimate = Estimate::factory()->create([
        'customer_id' => $customer->id
    ]);

    getJson("/api/v1/{$customer->company->slug}/customer/estimates/{$estimate->id}")
        ->assertOk();
});

test('rejects an invoice token on the estimate endpoint', function () {
    $estimate = Estimate::factory()->create([
        'customer_id' => Auth::guard('customer')->id(),
    ]);

    $emailLog = EmailLog::factory()->create([
        'mailable_type' => Invoice::class,
        'mailable_id' => $estimate->id,
        'token' => 'invoice-token-for-estimate',
    ]);

    getJson("/customer/estimates/{$emailLog->token}")->assertForbidden();
});

test('customer estimate mark as accepted', function () {
    $customer = Auth::guard('customer')->user();

    $estimate = Estimate::factory()->create([
        'status' => Estimate::STATUS_SENT,
        'estimate_date' => '1988-07-18',
        'expiry_date' => '1988-08-18',
        'customer_id' => $customer->id,
    ]);

    $status = [
        'status' => Estimate::STATUS_ACCEPTED
    ];

    $response = postJson("api/v1/{$customer->company->slug}/customer/estimate/{$estimate->id}/status", $status)
        ->assertOk();

    $this->assertEquals($response->json()['data']['status'], Estimate::STATUS_ACCEPTED);
});

test('customer estimate mark as rejected', function () {
    $customer = Auth::guard('customer')->user();

    $estimate = Estimate::factory()->create([
        'status' => Estimate::STATUS_SENT,
        'estimate_date' => '1988-07-18',
        'expiry_date' => '1988-08-18',
        'customer_id' => $customer->id,
    ]);

    $status = [
        'status' => Estimate::STATUS_REJECTED
    ];

    $response = postJson("api/v1/{$customer->company->slug}/customer/estimate/{$estimate->id}/status", $status)
        ->assertOk();

    $this->assertEquals($response->json()['data']['status'], Estimate::STATUS_REJECTED);
});

test('cross-tenant customer estimate access fails with 404', function () {
    $customer = Auth::guard('customer')->user();
    $otherCompany = \App\Models\Company::factory()->create();
    $estimate = Estimate::factory()->create([
        'company_id' => $otherCompany->id,
        'customer_id' => $customer->id,
    ]);

    postJson("api/v1/{$customer->company->slug}/customer/estimate/{$estimate->id}/status", [
        'status' => Estimate::STATUS_ACCEPTED,
    ])->assertNotFound();
});
