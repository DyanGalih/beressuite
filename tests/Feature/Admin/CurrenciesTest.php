<?php

use App\Models\Currency;
use App\Models\Invoice;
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

test('get all used currencies', function () {
    getJson("/api/v1/currencies/used")
        ->assertOk();
});

test('get all used currencies paginates and caps limit at 100', function () {
    $currencyIds = Currency::orderBy('id')->take(3)->pluck('id');
    foreach ($currencyIds as $currencyId) {
        Invoice::factory()->create([
            'company_id' => User::find(1)->companies()->first()->id,
            'currency_id' => $currencyId,
            'exchange_rate' => null,
        ]);
    }

    getJson('/api/v1/currencies/used?limit=2&page=1')
        ->assertOk()
        ->assertJsonCount(2, 'currencies')
        ->assertJsonPath('meta.current_page', 1)
        ->assertJsonPath('meta.per_page', 2)
        ->assertJsonPath('meta.last_page', 2)
        ->assertJsonPath('meta.total', 3);

    getJson('/api/v1/currencies/used?limit=2&page=2')
        ->assertOk()
        ->assertJsonCount(1, 'currencies')
        ->assertJsonPath('meta.current_page', 2)
        ->assertJsonPath('currencies.0.id', $currencyIds[2]);

    getJson('/api/v1/currencies/used?limit=250')
        ->assertOk()
        ->assertJsonPath('meta.per_page', 100);
});
