<?php

namespace Tests\Feature\Customer;

use App\Models\Customer;
use App\Models\EmailLog;
use App\Models\Estimate;
use App\Models\Invoice;
use App\Models\User;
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

    getJson("api/v1/{$customer->company->slug}/customer/estimates?page=1")->assertOk();
});

test('get customer estimates with multiple non-draft records loads without lazy loading violation', function () {
    $customer = Auth::guard('customer')->user();
    Estimate::factory()->count(3)->create([
        'customer_id' => $customer->id,
        'company_id' => $customer->company_id,
        'status' => 'SENT',
    ]);

    $response = getJson("api/v1/{$customer->company->slug}/customer/estimates?page=1");
    $response->assertOk()
        ->assertJsonCount(3, 'data');
    expect($response->json('data.0.company'))->not->toBeNull();
    expect($response->json('data.0.currency'))->not->toBeNull();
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

test('get estimate via token loads custom fields and taxes without lazy loading violation under strict mode', function () {
    $creator = User::find(1);
    $estimate = Estimate::factory()->create([
        'customer_id' => Auth::guard('customer')->id(),
        'creator_id' => $creator->id,
    ]);

    $item = \App\Models\EstimateItem::factory()->create([
        'estimate_id' => $estimate->id,
        'company_id' => $estimate->company_id,
    ]);

    $customField = \App\Models\CustomField::factory()->create([
        'company_id' => $estimate->company_id,
        'model_type' => 'EstimateItem',
    ]);

    \App\Models\CustomFieldValue::factory()->create([
        'custom_field_id' => $customField->id,
        'company_id' => $estimate->company_id,
        'custom_field_valuable_type' => \App\Models\EstimateItem::class,
        'custom_field_valuable_id' => $item->id,
        'type' => 'Input',
        'string_answer' => 'Item Custom Value',
    ]);

    $emailLog = EmailLog::factory()->create([
        'mailable_type' => Estimate::class,
        'mailable_id' => $estimate->id,
        'token' => 'estimate-token-test',
    ]);

    $response = getJson("/customer/estimates/{$emailLog->token}");
    $response->assertOk();
    expect($response->json('data.items.0.fields'))->not->toBeNull();
    expect($response->json('data.creator.id'))->toBe($creator->id);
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
