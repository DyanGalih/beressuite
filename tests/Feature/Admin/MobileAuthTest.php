<?php

namespace Tests\Feature\Admin;

use App\Models\Company;
use App\Models\User;
use Illuminate\Support\Facades\Artisan;
use Laravel\Sanctum\Sanctum;

use function Pest\Laravel\postJson;

beforeEach(function () {
    Artisan::call('db:seed', ['--class' => 'DatabaseSeeder', '--force' => true]);
    Artisan::call('db:seed', ['--class' => 'DemoSeeder', '--force' => true]);
});

test('user can log in via mobile auth endpoint', function () {
    $user = User::factory()->create([
        'email' => 'mobile-user@example.com',
        'password' => 'secret1234',
    ]);

    $response = postJson('/api/v1/auth/login', [
        'username' => 'mobile-user@example.com',
        'password' => 'secret1234',
        'device_name' => 'TestDevice',
    ]);

    $response->assertOk()
        ->assertJsonStructure([
            'type',
            'token',
        ]);
});

test('login issues a company-pinned token limited to configured abilities', function () {
    $user = User::factory()->create([
        'email' => 'pinned-user@example.com',
        'password' => 'secret1234',
    ]);
    $company = Company::create(['name' => 'Pinned Co', 'slug' => 'pinned-co']);
    $user->companies()->attach($company->id);

    postJson('/api/v1/auth/login', [
        'username' => 'pinned-user@example.com',
        'password' => 'secret1234',
        'device_name' => 'TestDevice',
        'company' => $company->id,
    ])->assertOk();

    $token = $user->tokens()->latest('id')->first();

    expect((int) $token->company_id)->toBe($company->id)
        ->and($token->abilities)->toBe(array_keys(config('api_tokens.abilities')))
        ->and($token->can('*'))->toBeFalse();
});

test('login defaults to the user first company when none is supplied', function () {
    $user = User::factory()->create([
        'email' => 'default-company@example.com',
        'password' => 'secret1234',
    ]);
    $company = Company::create(['name' => 'Default Co', 'slug' => 'default-co']);
    $user->companies()->attach($company->id);

    postJson('/api/v1/auth/login', [
        'username' => 'default-company@example.com',
        'password' => 'secret1234',
        'device_name' => 'TestDevice',
    ])->assertOk();

    expect((int) $user->tokens()->latest('id')->first()->company_id)->toBe($company->id);
});

test('login issues a bounded token for users without a company', function () {
    $user = User::factory()->create([
        'email' => 'no-company@example.com',
        'password' => 'secret1234',
    ]);

    $response = postJson('/api/v1/auth/login', [
        'username' => 'no-company@example.com',
        'password' => 'secret1234',
        'device_name' => 'TestDevice',
    ])->assertOk();

    $token = $user->tokens()->latest('id')->first();

    expect($token->company_id)->toBeNull()
        ->and($token->abilities)->toBe(array_keys(config('api_tokens.abilities')))
        ->and($token->can('*'))->toBeFalse();

    $this->withToken($response->json('token'))
        ->getJson('/api/v1/current-company')
        ->assertForbidden();
});

test('login rejects a company the user does not belong to', function () {
    $user = User::factory()->create([
        'email' => 'foreign-company@example.com',
        'password' => 'secret1234',
    ]);
    $company = Company::create(['name' => 'Foreign Co', 'slug' => 'foreign-co']);

    postJson('/api/v1/auth/login', [
        'username' => 'foreign-company@example.com',
        'password' => 'secret1234',
        'device_name' => 'TestDevice',
        'company' => $company->id,
    ])->assertForbidden();

    expect($user->tokens()->count())->toBe(0);
});

test('mobile login fails with invalid credentials', function () {
    User::factory()->create([
        'email' => 'mobile-user@example.com',
        'password' => 'secret1234',
    ]);

    $response = postJson('/api/v1/auth/login', [
        'username' => 'mobile-user@example.com',
        'password' => 'wrong-password',
        'device_name' => 'TestDevice',
    ]);

    $response->assertStatus(422)
        ->assertJsonValidationErrors(['email']);
});

test('authenticated mobile user can logout and revoke token', function () {
    $user = User::factory()->create();
    $token = $user->createToken('TestDevice');

    $response = postJson('/api/v1/auth/logout', [], [
        'Authorization' => 'Bearer '.$token->plainTextToken,
    ]);

    $response->assertOk()
        ->assertJson([
            'success' => true,
        ]);

    expect($user->tokens()->count())->toBe(0);
});

test('bootstrap exposes the super admin flag', function () {
    $user = User::where('role', 'super admin')->first();
    $company = $user->companies()->first();

    Sanctum::actingAs($user, ['*']);

    $this->withHeaders(['company' => $company->id])
        ->getJson('/api/v1/bootstrap')
        ->assertOk()
        ->assertJsonPath('current_user.is_super_admin', true);
});

test('mobile auth check endpoint reports authentication status', function () {
    $user = User::where('role', 'super admin')->first();
    $company = $user->companies()->first();

    Sanctum::actingAs($user, ['*']);

    $response = $this->withHeaders(['company' => $company->id])
        ->getJson('/api/v1/auth/check');
    $response->assertOk();
});

test('login-issued bearer token can reach the auth check endpoint', function () {
    $user = User::factory()->create([
        'email' => 'bearer-check@example.com',
        'password' => 'secret1234',
    ]);
    $company = Company::create(['name' => 'Bearer Co', 'slug' => 'bearer-co']);
    $user->companies()->attach($company->id);

    $login = postJson('/api/v1/auth/login', [
        'username' => 'bearer-check@example.com',
        'password' => 'secret1234',
        'device_name' => 'TestDevice',
        'company' => $company->id,
    ])->assertOk();

    // Sanctum::actingAs never builds a PersonalAccessToken, so the ability
    // middleware returns early and cannot catch an unmapped route. A real login
    // token is company-pinned and therefore resolves through the route map.
    $this->withHeaders([
        'Authorization' => 'Bearer '.$login->json('token'),
        'company' => $company->id,
    ])->getJson('/api/v1/auth/check')->assertOk();
});
