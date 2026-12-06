<?php

use App\Models\Company;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Support\Facades\Artisan;
use Laravel\Sanctum\Sanctum;

use function Pest\Laravel\get;
use function Pest\Laravel\getJson;

beforeEach(function () {
    Artisan::call('db:seed', ['--class' => 'DatabaseSeeder', '--force' => true]);
    Artisan::call('db:seed', ['--class' => 'DemoSeeder', '--force' => true]);
});

test('unauthenticated admin requests remain unauthorized', function () {
    getJson('api/v1/invoices')->assertUnauthorized();
});

test('a user without the invoice ability remains forbidden', function () {
    $company = User::find(1)->companies()->first();
    $user = User::factory()->create(['role' => 'user']);
    $user->companies()->attach($company->id);

    Sanctum::actingAs($user, ['*']);

    $this->withHeaders(['company' => $company->id]);

    getJson('api/v1/invoices')->assertForbidden();
});

test('cross-company invoice access remains forbidden', function () {
    $user = User::find(1);
    $company = $user->companies()->first();
    $otherCompany = Company::factory()->create();
    $invoice = Invoice::factory()->create(['company_id' => $otherCompany->id]);

    Sanctum::actingAs($user, ['*']);

    $this->withHeaders(['company' => $company->id]);

    getJson("api/v1/invoices/{$invoice->id}")->assertForbidden();
});

test('disabled customer portal access remains unauthorized', function () {
    $customer = Customer::factory()->create(['enable_portal' => false]);

    Sanctum::actingAs($customer, ['*'], 'customer');

    getJson("api/v1/{$customer->company->slug}/customer/dashboard")
        ->assertUnauthorized();
});

test('unauthenticated PDF access still redirects to login', function () {
    $invoice = Invoice::factory()->create();

    get("/invoices/pdf/{$invoice->unique_hash}")->assertRedirect('/login');
});

test('cron requests without the configured token remain unauthorized', function () {
    config(['services.cron_job.auth_token' => 'test-cron-token']);

    getJson('api/cron')->assertUnauthorized();
});

test('an unset cron token cannot authorize a request', function () {
    config(['services.cron_job.auth_token' => null]);

    getJson('api/cron', ['x-authorization-token' => '00'])->assertUnauthorized();
});

test('a company-pinned bearer token cannot access another company PDF', function () {
    $user = User::find(1);
    $company = $user->companies()->first();
    $otherCompany = Company::factory()->create();
    $invoice = Invoice::factory()->create(['company_id' => $otherCompany->id]);
    $token = $user->createToken('pdf', ['invoices:read']);
    $token->accessToken->forceFill(['company_id' => $company->id])->save();

    $this->withToken($token->plainTextToken)
        ->get("/invoices/pdf/{$invoice->unique_hash}")
        ->assertForbidden();
});

test('a bearer token without the PDF ability is forbidden', function () {
    $user = User::find(1);
    $company = $user->companies()->first();
    $invoice = Invoice::factory()->create(['company_id' => $company->id]);
    $token = $user->createToken('pdf', ['profile:read']);
    $token->accessToken->forceFill(['company_id' => $company->id])->save();

    $this->withToken($token->plainTextToken)
        ->get("/invoices/pdf/{$invoice->unique_hash}")
        ->assertForbidden();
});

test('bootstrap omits the legacy API token', function () {
    $user = User::find(1);
    $company = $user->companies()->first();
    Setting::setSetting('api_token', 'secret-value');
    $this->actingAs($user, 'web')->withHeaders(['company' => $company->id]);

    getJson('api/v1/bootstrap')
        ->assertOk()
        ->assertJsonMissingPath('global_settings.api_token');
});
