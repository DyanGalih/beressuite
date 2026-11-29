<?php

use App\Models\Company;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\Artisan;
use Laravel\Sanctum\Sanctum;

use function Pest\Laravel\get;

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

test('tax summary report can be previewed under strict mode without missing attribute errors', function () {
    $company = Company::first();

    $fromDate = Carbon::now()->subYear()->format('Y-m-d');
    $toDate = Carbon::now()->addYear()->format('Y-m-d');

    $response = get("/reports/tax-summary/{$company->unique_hash}?from_date={$fromDate}&to_date={$toDate}&preview=true");

    $response->assertOk();
});
