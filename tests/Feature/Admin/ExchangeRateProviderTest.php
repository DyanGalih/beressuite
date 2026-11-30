<?php

use App\Models\ExchangeRateProvider;
use App\Models\User;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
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

test('index loads exchange rate providers with company eager-loaded under strict mode', function () {
    $user = User::find(1);
    $company = $user->companies()->first();

    ExchangeRateProvider::factory()->count(3)->create([
        'company_id' => $company->id,
    ]);

    $response = getJson('/api/v1/exchange-rate-providers');

    $response->assertOk();
    $data = $response->json('data');
    expect($data)->toHaveCount(3);
    expect($data[0]['company']['id'])->toBe($company->id);
});

test('show loads exchange rate provider with company under strict mode', function () {
    $user = User::find(1);
    $company = $user->companies()->first();

    $provider = ExchangeRateProvider::factory()->create([
        'company_id' => $company->id,
    ]);

    $response = getJson("/api/v1/exchange-rate-providers/{$provider->id}");

    $response->assertOk();
    expect($response->json('data.company.id'))->toBe($company->id);
});

test('store loads exchange rate provider with company under strict mode', function () {
    Http::fake([
        'https://api.currencyfreaks.com/*' => Http::response(['rates' => ['INR' => 83.0]], 200),
    ]);

    $user = User::find(1);
    $company = $user->companies()->first();

    $response = postJson('/api/v1/exchange-rate-providers', [
        'driver' => 'currency_freak',
        'key' => 'valid-api-key',
        'active' => false,
        'currencies' => [],
    ]);

    $response->assertStatus(201);
    expect($response->json('data.company.id'))->toBe($company->id);
});

test('update loads exchange rate provider with company under strict mode', function () {
    Http::fake([
        'https://api.currencyfreaks.com/*' => Http::response(['rates' => ['INR' => 83.0]], 200),
    ]);

    $user = User::find(1);
    $company = $user->companies()->first();

    $provider = ExchangeRateProvider::factory()->create([
        'company_id' => $company->id,
        'driver' => 'currency_freak',
        'key' => 'initial-key',
        'active' => false,
    ]);

    $response = putJson("/api/v1/exchange-rate-providers/{$provider->id}", [
        'driver' => 'currency_freak',
        'key' => 'updated-key',
        'active' => false,
        'currencies' => [],
    ]);

    $response->assertStatus(200);
    expect($response->json('data.company.id'))->toBe($company->id);
});
