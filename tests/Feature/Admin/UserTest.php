<?php

use App\Http\Controllers\V1\Admin\Users\UsersController;
use App\Http\Requests\UserRequest;
use App\Models\Company;
use App\Models\User;
use Laravel\Sanctum\Sanctum;

use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;
use function Pest\Laravel\putJson;

beforeEach(function () {
    Artisan::call('db:seed', ['--class' => 'DatabaseSeeder', '--force' => true]);
    Artisan::call('db:seed', ['--class' => 'DemoSeeder', '--force' => true]);

    $user = User::where('role', 'super admin')->first();

    $this->withHeaders([
        'company' => $user->companies()->first()->id,
    ]);

    Sanctum::actingAs(
        $user,
        ['*']
    );
});

getJson('/api/v1/users')->assertOk();

test('store user using a form request', function () {
    $this->assertActionUsesFormRequest(
        UsersController::class,
        'store',
        UserRequest::class
    );
});

test('store user', function () {
    $data = [
        'name' => 'Test User',
        'email' => 'testuser@example.com',
        'phone' => '1234567890',
        'password' => 'password123',
        'companies' => [
            [
                'id' => 1,
                'role' => 'admin',
            ],
        ],
    ];

    postJson('/api/v1/users', $data)->assertStatus(201);

    $this->assertDatabaseHas('users', [
        'name' => 'Test User',
        'email' => 'testuser@example.com',
        'phone' => '1234567890',
    ]);
});

test('get user', function () {
    $user = User::factory()->create();
    $company = \App\Models\Company::first();
    $user->companies()->attach($company->id);

    $response = getJson("/api/v1/users/{$user->id}")->assertOk();

    expect($response->json('data'))->toHaveKey('companies')
        ->and($response->json('data.companies'))->not->toBeEmpty();
});

test('update user using a form request', function () {
    $this->assertActionUsesFormRequest(
        UsersController::class,
        'update',
        UserRequest::class
    );
});

test('update user', function () {
    $user = User::factory()->create();
    $user->companies()->attach(1);

    $data = [
        'name' => 'Updated User Name',
        'email' => $user->email,
        'phone' => '9876543210',
        'companies' => [
            [
                'id' => 1,
                'role' => 'admin',
            ],
        ],
    ];

    putJson("/api/v1/users/{$user->id}", $data)->assertOk();

    $this->assertDatabaseHas('users', [
        'id' => $user->id,
        'name' => 'Updated User Name',
        'phone' => '9876543210',
    ]);
});

test('update user preserves unmanaged memberships and roles', function () {
    $foreignOwner = User::factory()->create(['role' => 'admin']);
    $foreignCompany = Company::factory()->create(['owner_id' => $foreignOwner->id]);
    $foreignCompany->setupRoles();

    $targetUser = User::factory()->create();
    $targetUser->companies()->attach([1, $foreignCompany->id]);

    \Silber\Bouncer\BouncerFacade::scope()->to($foreignCompany->id);
    \Silber\Bouncer\BouncerFacade::assign('accountant')->to($targetUser);

    putJson("/api/v1/users/{$targetUser->id}", [
        'name' => 'Updated Shared User',
        'email' => $targetUser->email,
        'companies' => [
            ['id' => 1, 'role' => 'admin'],
            ['id' => $foreignCompany->id, 'role' => 'admin'],
        ],
    ])->assertOk();

    expect($targetUser->companies()->whereKey($foreignCompany->id)->exists())->toBeTrue()
        ->and($targetUser->roles->firstWhere('scope', $foreignCompany->id)->name)
        ->toBe('accountant');

    $unassignedCompany = Company::factory()->create(['owner_id' => $foreignOwner->id]);

    putJson("/api/v1/users/{$targetUser->id}", [
        'name' => 'Updated Shared User',
        'email' => $targetUser->email,
        'companies' => [
            ['id' => 1, 'role' => 'admin'],
            ['id' => $unassignedCompany->id, 'role' => 'admin'],
        ],
    ])->assertUnprocessable();
});

test('update user resolves roles for associative company keys', function () {
    $user = User::factory()->create();
    $user->companies()->attach(1);

    putJson("/api/v1/users/{$user->id}", [
        'name' => 'Updated Associative User',
        'email' => $user->email,
        'companies' => [
            'role' => [
                'id' => 1,
                'role' => 'admin',
            ],
        ],
    ])->assertOk();
});

test('delete users', function () {
    $user = User::factory()->create();
    $user->companies()->attach(1);

    postJson('/api/v1/users/delete', [
        'users' => [$user->id],
    ])->assertOk();

    $this->assertModelMissing($user);
});

test('unauthorized user cannot list users', function () {
    $nonAdmin = User::factory()->create();
    $nonAdmin->companies()->attach(1);
    $this->withHeaders(['company' => 1]);
    Sanctum::actingAs($nonAdmin, ['*']);

    getJson('/api/v1/users')->assertStatus(403);
});

test('show user endpoint includes scoped roles matching user companies', function () {
    $targetUser = User::factory()->create();
    $company1 = \App\Models\Company::find(1);
    $company2 = \App\Models\Company::factory()->create();
    $company2->setupRoles();

    $targetUser->companies()->attach([$company1->id, $company2->id]);

    \Silber\Bouncer\BouncerFacade::scope()->to($company1->id);
    \Silber\Bouncer\BouncerFacade::assign('admin')->to($targetUser);

    \Silber\Bouncer\BouncerFacade::scope()->to($company2->id);
    \Silber\Bouncer\BouncerFacade::assign('accountant')->to($targetUser);

    $response = getJson("/api/v1/users/{$targetUser->id}")
        ->assertOk();

    $userData = $response->json('data');
    expect($userData)->toHaveKey('roles')
        ->and($userData['roles'])->not->toBeEmpty();

    $roles = collect($userData['roles']);
    $c1Role = $roles->firstWhere('scope', $company1->id);
    $c2Role = $roles->firstWhere('scope', $company2->id);

    expect($c1Role)->not->toBeNull()
        ->and($c1Role['name'])->toBe('admin');

    expect($c2Role)->not->toBeNull()
        ->and($c2Role['name'])->toBe('accountant');
});

test('users index lists multiple users with companies without lazy loading violations under strict mode', function () {
    $company = \App\Models\Company::first();
    $extraUser1 = User::factory()->create();
    $extraUser2 = User::factory()->create();
    $extraUser1->companies()->attach($company->id);
    $extraUser2->companies()->attach($company->id);

    $response = getJson('/api/v1/users')
        ->assertOk();

    expect($response->json('data'))->not->toBeEmpty();
    expect($response->json('data.0.companies'))->not->toBeNull();
    // Company address relation is eager loaded
    $firstCompany = $response->json('data.0.companies.0');
    expect($firstCompany)->toBeArray();
});

test('user discovery endpoints exclude users outside the active company', function () {
    $foreignOwner = User::factory()->create(['role' => 'admin']);
    $foreignCompany = Company::factory()->create(['owner_id' => $foreignOwner->id]);
    $foreignUser = User::factory()->create([
        'name' => 'Foreign Search User',
        'email' => 'foreign-search-user@example.com',
    ]);
    $foreignUser->companies()->attach($foreignCompany->id);

    getJson('/api/v1/users')
        ->assertOk()
        ->assertJsonMissing(['id' => $foreignUser->id]);

    getJson('/api/v1/search?search=foreign-search-user@example.com')
        ->assertOk()
        ->assertJsonCount(0, 'users.data');

    getJson('/api/v1/search/user?email=foreign-search-user@example.com')
        ->assertOk()
        ->assertJsonCount(0, 'users.data');
});

test('user instance authorization rejects a foreign-company target', function () {
    $foreignOwner = User::factory()->create(['role' => 'admin']);
    $foreignCompany = Company::factory()->create(['owner_id' => $foreignOwner->id]);
    $targetUser = User::factory()->create();
    $targetUser->companies()->attach($foreignCompany->id);

    getJson("/api/v1/users/{$targetUser->id}")->assertForbidden();

    putJson("/api/v1/users/{$targetUser->id}", [
        'name' => 'Should Not Update',
        'email' => $targetUser->email,
        'companies' => [
            ['id' => 1, 'role' => 'admin'],
        ],
    ])->assertForbidden();

    expect(app(\App\Policies\UserPolicy::class)->delete(User::find(1), $targetUser))
        ->toBeFalse();
});

test('user creation rejects foreign company assignments and unsupported roles', function () {
    $foreignOwner = User::factory()->create(['role' => 'admin']);
    $foreignCompany = Company::factory()->create(['owner_id' => $foreignOwner->id]);

    postJson('/api/v1/users', [
        'name' => 'Foreign Assignment',
        'email' => 'foreign-assignment@example.com',
        'password' => 'password123',
        'companies' => [
            ['id' => $foreignCompany->id, 'role' => 'admin'],
        ],
    ])->assertUnprocessable();

    postJson('/api/v1/users', [
        'name' => 'Unsupported Role',
        'email' => 'unsupported-role@example.com',
        'password' => 'password123',
        'companies' => [
            ['id' => 1, 'role' => 'not-a-role'],
        ],
    ])->assertUnprocessable();

    $this->assertDatabaseMissing('users', ['email' => 'foreign-assignment@example.com']);
    $this->assertDatabaseMissing('users', ['email' => 'unsupported-role@example.com']);
});
