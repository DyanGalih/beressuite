<?php

use App\Http\Controllers\V1\Admin\Payment\PaymentMethodsController;
use App\Http\Requests\PaymentMethodRequest;
use App\Models\PaymentMethod;
use App\Models\User;
use App\Policies\PaymentMethodPolicy;
use Illuminate\Support\Facades\Artisan;
use Laravel\Sanctum\Sanctum;

use function Pest\Laravel\deleteJson;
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

test('get payment methods', function () {
    $response = getJson('api/v1/payment-methods?page=1');

    $response->assertOk();
});

test('create payment method', function () {
    $data = [
        'name' => 'demo name',
        'company_id' => User::find(1)->companies()->first()->id,
    ];

    $response = postJson('api/v1/payment-methods', $data);

    $response->assertStatus(201);

    $this->assertDatabaseHas('payment_methods', [
        'name' => $data['name'],
        'company_id' => $data['company_id'],
    ]);
});

test('store validates using a form request', function () {
    $this->assertActionUsesFormRequest(
        PaymentMethodsController::class,
        'store',
        PaymentMethodRequest::class
    );
});

test('get payment method', function () {
    $method = PaymentMethod::factory()->create();

    $response = getJson("api/v1/payment-methods/{$method->id}");

    $response->assertOk();

    $this->assertDatabaseHas('payment_methods', [
        'id' => $method->id,
        'name' => $method['name'],
        'company_id' => $method['company_id'],
    ]);
});

test('update payment method', function () {
    $method = PaymentMethod::factory()->create();

    $data = [
        'name' => 'updated name',
    ];

    $response = putJson("api/v1/payment-methods/{$method->id}", $data);

    $response->assertOk();

    $this->assertDatabaseHas('payment_methods', [
        'id' => $method->id,
        'name' => $data['name'],
    ]);
});

test('rejects updating a payment method from another company', function () {
    $user = User::find(1);
    $companyA = $user->companies()->first();
    $companyB = \App\Models\Company::create([
        'name' => 'Payment Method Company B',
        'owner_id' => $user->id,
        'slug' => 'payment-method-company-b',
        'unique_hash' => 'payment-method-company-b-hash',
    ]);
    $user->companies()->attach($companyB->id);
    $method = PaymentMethod::factory()->create(['company_id' => $companyA->id]);

    $this->withHeaders(['company' => $companyB->id])
        ->putJson("api/v1/payment-methods/{$method->id}", ['name' => 'Cross-company rename'])
        ->assertForbidden();

    expect($method->fresh()->company_id)->toBe($companyA->id)
        ->and($method->fresh()->name)->not->toBe('Cross-company rename');
});

test('update validates using a form request', function () {
    $this->assertActionUsesFormRequest(
        PaymentMethodsController::class,
        'update',
        PaymentMethodRequest::class
    );
});

test('delete payment method', function () {
    $method = PaymentMethod::factory()->create();

    $response = deleteJson('api/v1/payment-methods/'.$method->id);

    $response->assertOk();

    $this->assertModelMissing($method);
});

test('view-only users cannot create payment methods', function () {
    $owner = User::find(1);
    $company = $owner->companies()->first();
    $user = User::factory()->create(['role' => 'user']);
    $user->companies()->attach($company->id);

    Sanctum::actingAs($user, ['*']);

    postJson('api/v1/payment-methods', [
        'name' => 'Read-only payment method',
        'company_id' => $company->id,
    ])->assertForbidden();
});

test('view-only users cannot mutate payment methods through any policy write method', function () {
    $owner = User::find(1);
    $company = $owner->companies()->first();
    $user = User::factory()->create(['role' => 'user']);
    $user->companies()->attach($company->id);
    $method = PaymentMethod::factory()->create(['company_id' => $company->id]);

    Sanctum::actingAs($user, ['*']);
    $this->withHeaders(['company' => $company->id]);
    $policy = new PaymentMethodPolicy();

    expect($policy->create($user))->toBeFalse()
        ->and($policy->update($user, $method))->toBeFalse()
        ->and($policy->delete($user, $method))->toBeFalse()
        ->and($policy->restore($user, $method))->toBeFalse()
        ->and($policy->forceDelete($user, $method))->toBeFalse();
});
