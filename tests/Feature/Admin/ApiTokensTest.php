<?php

use App\Models\Company;
use App\Models\CustomField;
use App\Models\ExchangeRateProvider;
use App\Models\PersonalAccessToken;
use App\Models\User;
use Laravel\Sanctum\Sanctum;
use Silber\Bouncer\BouncerFacade;

function createOwnerWithCompanies(): array
{
    $companyA = Company::create(['name' => 'Token Co A', 'slug' => 'token-co-a']);
    $companyB = Company::create(['name' => 'Token Co B', 'slug' => 'token-co-b']);

    $owner = User::create([
        'name' => 'Owner User',
        'email' => 'owner-'.uniqid().'@example.test',
        'password' => bcrypt('password'),
        'role' => 'super admin',
    ]);
    $owner->companies()->attach([$companyA->id, $companyB->id]);
    $companyA->forceFill(['owner_id' => $owner->id])->save();
    $companyB->forceFill(['owner_id' => $owner->id])->save();

    BouncerFacade::scope()->to($companyA->id);
    BouncerFacade::allow($owner)->everything();
    BouncerFacade::scope()->to($companyB->id);
    BouncerFacade::allow($owner)->everything();

    $nonOwner = User::create([
        'name' => 'Staff User',
        'email' => 'staff-'.uniqid().'@example.test',
        'password' => bcrypt('password'),
        'role' => 'admin',
    ]);
    $nonOwner->companies()->attach([$companyA->id]);

    return [$owner, $nonOwner, $companyA, $companyB];
}

test('owner can create, list, rotate, and revoke company-pinned API tokens without exposing hashes', function () {
    [$owner, , $companyA, $companyB] = createOwnerWithCompanies();

    Sanctum::actingAs($owner, ['*']);

    // Wildcard ability is rejected on creation
    $this->withHeader('company', (string) $companyA->id)
        ->postJson('/api/v1/api-tokens', [
            'name' => 'Bad Wildcard',
            'abilities' => ['*'],
        ])
        ->assertStatus(422);

    // Create scoped token for Company A
    $createResponse = $this->withHeader('company', (string) $companyA->id)
        ->postJson('/api/v1/api-tokens', [
            'name' => 'ERP Sync',
            'abilities' => ['invoices:read', 'company:read'],
            'expires_at' => now()->addDays(30)->toIso8601String(),
        ]);

    $createResponse->assertStatus(201)
        ->assertJsonPath('data.name', 'ERP Sync')
        ->assertJsonPath('data.company_id', $companyA->id)
        ->assertJsonPath('data.abilities', ['invoices:read', 'company:read']);

    $plainToken = $createResponse->json('plain_text_token');
    $tokenId = $createResponse->json('data.id');

    expect($plainToken)->toBeString()->toContain('|');

    // Listing for Company A shows metadata only (no hash or plaintext)
    $listA = $this->withHeader('company', (string) $companyA->id)
        ->getJson('/api/v1/api-tokens');

    $listA->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $tokenId)
        ->assertJsonMissingPath('data.0.token')
        ->assertJsonMissingPath('data.0.plain_text_token');

    // Listing for Company B does NOT include Company A's token
    $this->withHeader('company', (string) $companyB->id)
        ->getJson('/api/v1/api-tokens')
        ->assertOk()
        ->assertJsonCount(0, 'data');

    // Company B cannot rotate or revoke Company A's token
    $this->withHeader('company', (string) $companyB->id)
        ->postJson("/api/v1/api-tokens/{$tokenId}/rotate")
        ->assertNotFound();

    $this->withHeader('company', (string) $companyB->id)
        ->deleteJson("/api/v1/api-tokens/{$tokenId}")
        ->assertNotFound();

    // Rotate token in Company A
    $rotateResponse = $this->withHeader('company', (string) $companyA->id)
        ->postJson("/api/v1/api-tokens/{$tokenId}/rotate");

    $rotateResponse->assertOk()
        ->assertJsonPath('data.name', 'ERP Sync')
        ->assertJsonPath('data.company_id', $companyA->id);

    $newTokenId = $rotateResponse->json('data.id');
    expect($newTokenId)->not->toBe($tokenId);
    expect(PersonalAccessToken::find($tokenId))->toBeNull();

    // Rotating the already-consumed original token fails with 404
    $this->withHeader('company', (string) $companyA->id)
        ->postJson("/api/v1/api-tokens/{$tokenId}/rotate")
        ->assertNotFound();

    // Revoke rotated token
    $this->withHeader('company', (string) $companyA->id)
        ->deleteJson("/api/v1/api-tokens/{$newTokenId}")
        ->assertOk()
        ->assertJsonPath('success', true);

    expect(PersonalAccessToken::find($newTokenId))->toBeNull();
});

test('non-owner users are forbidden from managing API tokens', function () {
    [, $nonOwner, $companyA] = createOwnerWithCompanies();

    Sanctum::actingAs($nonOwner, ['*']);

    $this->withHeader('company', (string) $companyA->id)
        ->getJson('/api/v1/api-tokens')
        ->assertForbidden();

    $this->withHeader('company', (string) $companyA->id)
        ->postJson('/api/v1/api-tokens', [
            'name' => 'Unauthorized Token',
            'abilities' => ['invoices:read'],
        ])
        ->assertForbidden();
});

test('company owner without super admin role is forbidden from token management', function () {
    $company = Company::create(['name' => 'Admin Owner Co', 'slug' => 'admin-owner-co']);
    $owner = User::create([
        'name' => 'Admin Owner',
        'email' => 'admin-owner-'.uniqid().'@example.test',
        'password' => bcrypt('password'),
        'role' => 'admin',
    ]);
    $owner->companies()->attach($company->id);
    $company->forceFill(['owner_id' => $owner->id])->save();
    $managedToken = $owner->createToken('Owner Token', ['invoices:read']);
    $managedToken->accessToken->forceFill(['company_id' => $company->id])->save();

    Sanctum::actingAs($owner, ['*']);

    $this->withHeader('company', (string) $company->id)
        ->getJson('/api/v1/api-tokens')
        ->assertForbidden();

    $this->withHeader('company', (string) $company->id)
        ->postJson('/api/v1/api-tokens', [
            'name' => 'Owner Token',
            'abilities' => ['invoices:read'],
        ])
        ->assertForbidden();

    $this->withHeader('company', (string) $company->id)
        ->postJson("/api/v1/api-tokens/{$managedToken->accessToken->id}/rotate")
        ->assertForbidden();

    $this->withHeader('company', (string) $company->id)
        ->deleteJson("/api/v1/api-tokens/{$managedToken->accessToken->id}")
        ->assertForbidden();

    expect(PersonalAccessToken::find($managedToken->accessToken->id))->not->toBeNull();
});

test('rotation keeps the original token owner', function () {
    [$superAdmin, $staff, $companyA] = createOwnerWithCompanies();

    Sanctum::actingAs($superAdmin, ['*']);

    $staffToken = $staff->createToken('Staff Sync', ['invoices:read']);
    $staffToken->accessToken->forceFill(['company_id' => $companyA->id])->save();

    $response = $this->withHeader('company', (string) $companyA->id)
        ->postJson("/api/v1/api-tokens/{$staffToken->accessToken->id}/rotate");

    $response->assertOk();

    $replacement = PersonalAccessToken::find($response->json('data.id'));

    expect((int) $replacement->tokenable_id)->toBe($staff->id)
        ->and($replacement->tokenable_type)->toBe($staff->getMorphClass());
});

// 11.1: rotation may not resurrect an expired credential with the default Sanctum lifetime.
test('rotating an expired token is rejected without reviving it', function () {
    [$superAdmin, $staff, $companyA] = createOwnerWithCompanies();

    $expired = $staff->createToken('Expired Rotate', ['invoices:read'], now()->subMinute());
    $expired->accessToken->forceFill(['company_id' => $companyA->id])->save();
    $expiredId = $expired->accessToken->id;

    Sanctum::actingAs($superAdmin, ['*']);

    $this->withHeader('company', (string) $companyA->id)
        ->postJson("/api/v1/api-tokens/{$expiredId}/rotate")
        ->assertForbidden();

    $token = PersonalAccessToken::find($expiredId);

    expect($token)->not->toBeNull()
        ->and($token->expires_at->isPast())->toBeTrue();
});

test('company-pinned token auto-pins company, blocks mismatched company header, and enforces abilities', function () {
    [$owner, , $companyA, $companyB] = createOwnerWithCompanies();

    $issued = $owner->createToken('Read Only Sync', ['company:read', 'invoices:read', 'profile:read']);
    $issued->accessToken->forceFill(['company_id' => $companyA->id])->save();
    $bearer = $issued->plainTextToken;

    // Auto-pins to Company A even without company header
    $this->withToken($bearer)
        ->getJson('/api/v1/current-company')
        ->assertOk()
        ->assertJsonPath('data.id', $companyA->id);

    // Mismatched company header is rejected with 403 even though owner belongs to Company B
    $this->withToken($bearer)
        ->getJson('/api/v1/current-company', ['company' => (string) $companyB->id])
        ->assertForbidden();

    // Allowed read ability passes
    $this->withToken($bearer)
        ->getJson('/api/v1/invoices')
        ->assertOk();

    // Disallowed write ability is rejected with 403
    $this->withToken($bearer)
        ->postJson('/api/v1/invoices', [])
        ->assertForbidden();

    // Exact-path company:read route (/api/v1/date/formats) succeeds
    $this->withToken($bearer)
        ->getJson('/api/v1/date/formats')
        ->assertOk();

    // Search endpoints (which can return users/customers) are denied to company:read tokens
    $this->withToken($bearer)
        ->getJson('/api/v1/search')
        ->assertForbidden();

    $this->withToken($bearer)
        ->getJson('/api/v1/search/user')
        ->assertForbidden();

    // Session-wide endpoints that span resources or settings stay denied
    $this->withToken($bearer)
        ->getJson('/api/v1/bootstrap')
        ->assertForbidden();

    $this->withToken($bearer)
        ->getJson('/api/v1/config?key=app_name')
        ->assertForbidden();

    $this->withToken($bearer)
        ->getJson('/api/v1/number-placeholders')
        ->assertForbidden();

    // Nested mail configuration is explicitly denied despite the company prefix
    $this->withToken($bearer)
        ->getJson('/api/v1/company/mail/config')
        ->assertForbidden();

    // Exchange-rate provider credentials stay read-only for integration tokens
    $this->withToken($bearer)
        ->postJson('/api/v1/exchange-rate-providers', [])
        ->assertForbidden();

    // Mapped reference and self-service reads are reachable
    $this->withToken($bearer)
        ->getJson('/api/v1/me')
        ->assertOk();

    $this->withToken($bearer)
        ->getJson('/api/v1/company/settings?settings[]=currency')
        ->assertOk();

    $this->withToken($bearer)
        ->getJson('/api/v1/used-currencies')
        ->assertOk();

    $this->withToken($bearer)
        ->getJson('/api/v1/supported-currencies')
        ->assertOk();

    $this->withToken($bearer)
        ->getJson('/api/v1/notes')
        ->assertOk();

    $this->withToken($bearer)
        ->getJson('/api/v1/custom-fields')
        ->assertOk();

    // High-privilege admin/secret routes are denied by default
    $this->withToken($bearer)
        ->getJson('/api/v1/users')
        ->assertForbidden();

    $this->withToken($bearer)
        ->getJson('/api/v1/api-tokens')
        ->assertForbidden();
});

test('profile write tokens cannot change credentials', function () {
    [$owner, , $companyA] = createOwnerWithCompanies();

    $issued = $owner->createToken('Profile Sync', ['profile:write']);
    $issued->accessToken->forceFill(['company_id' => $companyA->id])->save();
    $originalPassword = $owner->fresh()->password;
    $originalEmail = $owner->email;

    $this->withToken($issued->plainTextToken)
        ->putJson('/api/v1/me', [
            'name' => 'Updated Name',
            'email' => 'changed@example.test',
        ])
        ->assertUnprocessable();

    expect($owner->fresh()->email)->toBe($originalEmail);

    $this->withToken($issued->plainTextToken)
        ->putJson('/api/v1/me', [
            'name' => 'Updated Name',
            'email' => $originalEmail,
            'password' => 'new-password',
        ])
        ->assertUnprocessable();

    expect($owner->fresh()->password)->toBe($originalPassword);
});

test('profile token responses stay scoped to the pinned company', function () {
    [$owner, , $companyA, $companyB] = createOwnerWithCompanies();

    $issued = $owner->createToken('Profile Sync', ['profile:read', 'profile:write']);
    $issued->accessToken->forceFill(['company_id' => $companyA->id])->save();

    $response = $this->withToken($issued->plainTextToken)
        ->getJson('/api/v1/me')
        ->assertOk()
        ->assertJsonCount(1, 'data.companies')
        ->assertJsonMissingPath('data.roles');

    expect($response->json('data.companies.0.id'))->toBe($companyA->id)
        ->and($response->json('data.companies.0.id'))->not->toBe($companyB->id);

    $this->withToken($issued->plainTextToken)
        ->putJson('/api/v1/me', [
            'name' => 'Scoped Owner',
            'email' => $owner->email,
        ])
        ->assertOk()
        ->assertJsonCount(1, 'data.companies')
        ->assertJsonMissingPath('data.roles');
});

test('token pinned to one company cannot read another company settings', function () {
    [$owner, , $companyA, $companyB] = createOwnerWithCompanies();

    $issued = $owner->createToken('Company B Sync', ['company:read']);
    $issued->accessToken->forceFill(['company_id' => $companyB->id])->save();

    $this->withToken($issued->plainTextToken)
        ->getJson('/api/v1/company/settings?settings[]=currency', ['company' => (string) $companyA->id])
        ->assertForbidden();
});

test('token pinned to one company cannot access another company custom fields', function () {
    [$owner, , $companyA, $companyB] = createOwnerWithCompanies();

    $customField = CustomField::factory()->create([
        'company_id' => $companyB->id,
    ]);
    $issued = $owner->createToken('Custom Field Sync', ['company:read', 'company:write']);
    $issued->accessToken->forceFill(['company_id' => $companyA->id])->save();

    $this->withToken($issued->plainTextToken)
        ->getJson("/api/v1/custom-fields/{$customField->id}")
        ->assertForbidden();

    $this->withToken($issued->plainTextToken)
        ->putJson("/api/v1/custom-fields/{$customField->id}", CustomField::factory()->raw())
        ->assertForbidden();

    $this->withToken($issued->plainTextToken)
        ->deleteJson("/api/v1/custom-fields/{$customField->id}")
        ->assertForbidden();

    expect(CustomField::find($customField->id))->not->toBeNull();
});

test('token pinned to one company cannot read another company exchange provider', function () {
    [$owner, , $companyA, $companyB] = createOwnerWithCompanies();

    $provider = ExchangeRateProvider::factory()->create([
        'company_id' => $companyB->id,
        'driver_config' => ['url' => 'https://private.example.test'],
    ]);
    $issued = $owner->createToken('Exchange Rate Sync', ['company:read']);
    $issued->accessToken->forceFill(['company_id' => $companyA->id])->save();

    $this->withToken($issued->plainTextToken)
        ->getJson("/api/v1/exchange-rate-providers/{$provider->id}")
        ->assertForbidden();
});

// Codex P2 (PRRT_kwDOVrPRtc6_e4zv): a pinned company:write token must reach the
// exchange-rate-provider create endpoint; the controller + policy still authorize.
test('token pinned to one company can create an exchange rate provider with company:write', function () {
    [$owner, , $companyA] = createOwnerWithCompanies();

    $issued = $owner->createToken('Provider Manage', ['company:write']);
    $issued->accessToken->forceFill(['company_id' => $companyA->id])->save();

    // store() probes the provider before persisting; stub the outbound call.
    \Illuminate\Support\Facades\Http::fake([
        '*' => \Illuminate\Support\Facades\Http::response(['success' => true, 'rates' => ['INR' => 83.0]], 200),
    ]);

    $this->withToken($issued->plainTextToken)
        ->postJson('/api/v1/exchange-rate-providers', [
            'driver' => 'currency_freak',
            'key' => 'provider-test-key',
            'active' => false,
            'currencies' => [],
        ])
        ->assertCreated();
});

// 11.2: the static country list is public by design and maps to no token ability, so the
// removal of its route_map entry changes nothing for existing callers.
test('countries is public and resolves no token ability', function () {
    expect(config('api_tokens.route_map.countries'))->toBeNull();

    $this->getJson('/api/v1/countries')->assertOk();

    [$owner, , $companyA] = createOwnerWithCompanies();

    $issued = $owner->createToken('Reference Sync', ['company:read']);
    $issued->accessToken->forceFill(['company_id' => $companyA->id])->save();

    $this->withToken($issued->plainTextToken)
        ->getJson('/api/v1/countries')
        ->assertOk();
});

test('expired API token is rejected with 401', function () {
    [$owner, , $companyA] = createOwnerWithCompanies();

    $issued = $owner->createToken('Expired Sync', ['company:read'], now()->subMinute());
    $issued->accessToken->forceFill(['company_id' => $companyA->id])->save();

    $this->withToken($issued->plainTextToken)
        ->getJson('/api/v1/current-company')
        ->assertUnauthorized();
});
