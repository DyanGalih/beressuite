<?php

use App\Http\Controllers\V1\Admin\Company\CompaniesController;
use App\Http\Requests\CompaniesRequest;
use App\Models\Company;
use App\Models\User;
use Illuminate\Support\Facades\Artisan;
use Laravel\Sanctum\Sanctum;

use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;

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

test('store user using a form request', function () {
    $this->assertActionUsesFormRequest(
        CompaniesController::class,
        'store',
        CompaniesRequest::class
    );
});

test('store company', function () {
    $company = Company::factory()->raw([
        'currency' => 12,
        'address' => [
            'country_id' => 12
        ]
    ]);

    postJson('/api/v1/companies', $company)
        ->assertStatus(201);

    $company = collect($company)
        ->only([
            'name'
        ])
        ->toArray();

    $this->assertDatabaseHas('companies', $company);
});

test('delete company', function () {
    postJson('/api/v1/companies/delete', ["xyz"])
        ->assertStatus(422);
});

test('transfer ownership', function () {
    $company = User::findOrFail(1)->companies()->firstOrFail();

    $user = User::factory()->create();
    $user->companies()->attach($company->id);

    postJson('/api/v1/transfer/ownership/'.$user->id)
        ->assertOk();
});

test('transfer ownership rejects non-members and missing users without changing the owner', function () {
    $company = User::findOrFail(1)->companies()->firstOrFail();
    $ownerId = $company->owner_id;
    $foreignUser = User::factory()->create();

    postJson('/api/v1/transfer/ownership/'.$foreignUser->id)
        ->assertStatus(422)
        ->assertJsonValidationErrors(['user']);

    expect($company->fresh()->owner_id)->toBe($ownerId);

    postJson('/api/v1/transfer/ownership/999999')
        ->assertNotFound();

    expect($company->fresh()->owner_id)->toBe($ownerId);
});

test('get companies', function () {
    getJson('/api/v1/companies')
        ->assertOk();
});
