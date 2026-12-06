<?php

use App\Http\Controllers\V1\Admin\Customer\CustomersController;
use App\Http\Requests\CustomerRequest;
use App\Models\Customer;
use App\Models\CustomField;
use App\Models\Invoice;
use App\Models\User;
use Illuminate\Support\Facades\Artisan;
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

test('get customers', function () {
    $response = getJson('api/v1/customers?page=1');

    $response->assertOk();
});

test('customer stats', function () {
    $customer = Customer::factory()->create();
    $customer->addresses()->create([
        'name' => 'Billing Address',
        'type' => 'billing',
    ]);

    $invoice = Invoice::factory()->create([
        'customer_id' => $customer->id,
    ]);

    $response = getJson("api/v1/customers/{$customer->id}/stats");

    $response->assertStatus(200)
        ->assertJsonStructure([
            'data' => [
                'id',
                'name',
                'billing',
                'fields',
                'company',
                'currency',
            ],
        ]);
});

test('customer stats and show with custom field values loads without lazy loading violation', function () {
    $customer = Customer::factory()->create();
    $customField = CustomField::factory()->create([
        'company_id' => $customer->company_id,
    ]);
    $customer->fields()->create([
        'custom_field_id' => $customField->id,
        'company_id' => $customer->company_id,
        'type' => 'string',
        'boolean_answer' => null,
        'date_time_answer' => null,
        'number_answer' => null,
        'string_answer' => 'Test answer',
    ]);

    $statsResponse = getJson("api/v1/customers/{$customer->id}/stats");
    $statsResponse->assertOk();
    $statsFields = $statsResponse->json('data.fields');
    expect($statsFields)->toHaveCount(1);
    expect($statsFields[0]['custom_field']['id'])->toBe($customField->id);
    expect($statsFields[0]['company']['id'])->toBe($customer->company_id);

    $showResponse = getJson("api/v1/customers/{$customer->id}");
    $showResponse->assertOk();
    $showFields = $showResponse->json('data.fields');
    expect($showFields)->toHaveCount(1);
    expect($showFields[0]['custom_field']['id'])->toBe($customField->id);
    expect($showFields[0]['company']['id'])->toBe($customer->company_id);
});

test('customer without address omits address keys rather than returning null', function () {
    $customer = Customer::factory()->create();

    $response = getJson("api/v1/customers/{$customer->id}");

    $response->assertOk();
    $data = $response->json('data');
    $this->assertArrayNotHasKey('billing', $data);
    $this->assertArrayNotHasKey('shipping', $data);
});

test('create customer', function () {
    $customer = Customer::factory()->raw([
        'shipping' => [
            'name' => 'newName',
            'address_street_1' => 'address'
        ],
        'billing' => [
            'name' => 'newName',
            'address_street_1' => 'address'
        ]
    ]);

    postJson('api/v1/customers', $customer)
        ->assertOk();

    $this->assertDatabaseHas('customers', [
        'name' => $customer['name'],
        'email' => $customer['email']
    ]);
});

test('store validates using a form request', function () {
    $this->assertActionUsesFormRequest(
        CustomersController::class,
        'store',
        CustomerRequest::class
    );
});

test('get customer', function () {
    $customer = Customer::factory()->create();
    $customer->addresses()->create([
        'name' => 'Billing Address',
        'type' => 'billing',
    ]);
    $customer->addresses()->create([
        'name' => 'Shipping Address',
        'type' => 'shipping',
    ]);

    $response = getJson("api/v1/customers/{$customer->id}");

    $this->assertDatabaseHas('customers', [
        'id' => $customer->id,
        'name' => $customer['name'],
        'email' => $customer['email']
    ]);

    $response->assertOk()
        ->assertJsonStructure([
            'data' => [
                'id',
                'name',
                'email',
                'billing',
                'shipping',
                'fields',
                'company',
                'currency',
            ],
        ]);
});

test('update customer', function () {
    $customer = Customer::factory()->create();

    $customer1 = Customer::factory()->raw([
        'shipping' => [
            'name' => 'newName',
            'address_street_1' => 'address'
        ],
        'billing' => [
            'name' => 'newName',
            'address_street_1' => 'address'
        ]
    ]);

    $response = putJson('api/v1/customers/'.$customer->id, $customer1);

    $customer1 = collect($customer1)
        ->only([
            'email'
        ])
        ->merge([
            'creator_id' => Auth::id()
        ])
        ->toArray();

    $response->assertOk();

    $this->assertDatabaseHas('customers', $customer1);
});

test('update validates using a form request', function () {
    $this->assertActionUsesFormRequest(
        CustomersController::class,
        'update',
        CustomerRequest::class
    );
});

test('search customers', function () {
    $filters = [
        'page' => 1,
        'limit' => 15,
        'search' => 'doe',
        'email' => '.com',
    ];

    $queryString = http_build_query($filters, '', '&');

    $response = getJson('api/v1/customers?'.$queryString);

    $response->assertOk();
});

test('delete multiple customer', function () {
    $customers = Customer::factory()->count(4)->create();

    $ids = $customers->pluck('id');

    $data = [
        'ids' => $ids,
    ];

    $response = postJson('api/v1/customers/delete', $data);

    $response
        ->assertOk()
        ->assertJson([
            'success' => true,
        ]);
});

// [cftg-3][1.4] Red before fix (base bff507c7): customers currently persist foreign ids.
test('customer create rejects foreign custom-field ids with zero surviving rows', function () {
    $company = \App\Models\User::find(1)->companies()->first();
    $foreign = \App\Models\Company::create([
        'name' => 'CFTG Foreign Cust Co', 'owner_id' => \App\Models\User::find(1)->id,
        'slug' => 'cftg-foreign-cust', 'unique_hash' => 'cftg-foreign-cust-hash',
    ]);
    $foreignField = \App\Models\CustomField::factory()->create(['company_id' => $foreign->id, 'model_type' => 'Customer', 'type' => 'Input']);
    $ownField = \App\Models\CustomField::factory()->create(['company_id' => $company->id, 'model_type' => 'Customer', 'type' => 'Input']);

    $customer = \App\Models\Customer::factory()->raw([
        'shipping' => ['name' => 'cftg', 'address_street_1' => 'a'],
        'billing' => ['name' => 'cftg', 'address_street_1' => 'a'],
        'customFields' => [['id' => $ownField->id, 'value' => 'own'], ['id' => $foreignField->id, 'value' => 'foreign']],
    ]);

    $this->postJson('api/v1/customers', $customer)
        ->assertUnprocessable()
        ->assertJsonValidationErrors('customFields');

    expect(\App\Models\CustomFieldValue::whereIn('custom_field_id', [$ownField->id, $foreignField->id])->exists())->toBeFalse();
});

test('customer updateCustomFields rejects foreign id and still saves own id', function () {
    $company = \App\Models\User::find(1)->companies()->first();
    $foreign = \App\Models\Company::create([
        'name' => 'CFTG Foreign CustUpd Co', 'owner_id' => \App\Models\User::find(1)->id,
        'slug' => 'cftg-foreign-custupd', 'unique_hash' => 'cftg-foreign-custupd-hash',
    ]);
    $foreignField = \App\Models\CustomField::factory()->create(['company_id' => $foreign->id, 'model_type' => 'Customer', 'type' => 'Input']);
    $ownField = \App\Models\CustomField::factory()->create(['company_id' => $company->id, 'model_type' => 'Customer', 'type' => 'Input']);
    $customer = \App\Models\Customer::factory()->create(['company_id' => $company->id]);

    $thrown = null;

    try {
        $customer->updateCustomFields([['id' => $foreignField->id, 'value' => 'z']]);
    } catch (\Illuminate\Validation\ValidationException $e) {
        $thrown = $e;
    }

    expect($thrown)->not->toBeNull()
        ->and(\App\Models\CustomFieldValue::where('custom_field_id', $foreignField->id)->exists())->toBeFalse();

    $customer->updateCustomFields([['id' => $ownField->id, 'value' => 'valid own']]);
    expect(\App\Models\CustomFieldValue::where('custom_field_id', $ownField->id)->exists())->toBeTrue();
});
