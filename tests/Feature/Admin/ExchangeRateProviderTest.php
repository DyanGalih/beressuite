<?php

use App\Models\Company;
use App\Models\ExchangeRateProvider;
use App\Models\User;
use Illuminate\Support\Facades\Artisan;
use Laravel\Sanctum\Sanctum;

use function Pest\Laravel\getJson;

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
