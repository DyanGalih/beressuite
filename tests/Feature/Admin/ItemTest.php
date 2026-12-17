<?php

use App\Http\Controllers\V1\Admin\Item\ItemsController;
use App\Http\Requests\ItemsRequest;
use App\Models\Item;
use App\Models\Tax;
use App\Models\User;
use App\Policies\UnitPolicy;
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

test('get items', function () {
    $response = getJson('api/v1/items?page=1');

    $response->assertOk();
});

test('view-only users cannot create units', function () {
    $owner = User::find(1);
    $company = $owner->companies()->first();
    $user = User::factory()->create(['role' => 'user']);
    $user->companies()->attach($company->id);

    Sanctum::actingAs($user, ['*']);

    postJson('api/v1/units', ['name' => 'Read-only unit'])
        ->assertForbidden();
});

test('view-only users cannot mutate units through any policy write method', function () {
    $owner = User::find(1);
    $company = $owner->companies()->first();
    $user = User::factory()->create(['role' => 'user']);
    $user->companies()->attach($company->id);
    $unit = \App\Models\Unit::factory()->create(['company_id' => $company->id]);

    Sanctum::actingAs($user, ['*']);
    $this->withHeaders(['company' => $company->id]);
    $policy = new UnitPolicy();

    expect($policy->create($user))->toBeFalse()
        ->and($policy->update($user, $unit))->toBeFalse()
        ->and($policy->delete($user, $unit))->toBeFalse()
        ->and($policy->restore($user, $unit))->toBeFalse()
        ->and($policy->forceDelete($user, $unit))->toBeFalse();
});

test('create item', function () {
    $item = Item::factory()->raw([
        'taxes' => [
            Tax::factory()->raw(),
            Tax::factory()->raw(),
        ],
    ]);

    $response = postJson('api/v1/items', $item);

    $this->assertDatabaseHas('items', [
        'name' => $item['name'],
        'description' => $item['description'],
        'price' => $item['price'],
        'company_id' => $item['company_id'],
    ]);

    $this->assertDatabaseHas('taxes', [
        'item_id' => $response->getData()->data->id,
    ]);

    $response->assertOk();
});

test('create item with collective_tax in taxes payload succeeds under strict mode', function () {
    $taxRaw1 = Tax::factory()->raw();
    $taxRaw1['collective_tax'] = 0;
    $taxRaw2 = Tax::factory()->raw();
    $taxRaw2['collective_tax'] = 0;

    $item = Item::factory()->raw([
        'taxes' => [
            $taxRaw1,
            $taxRaw2,
        ],
    ]);

    $response = postJson('api/v1/items', $item);

    $response->assertOk();
    $this->assertDatabaseHas('items', [
        'name' => $item['name'],
        'company_id' => $item['company_id'],
    ]);
});

test('create item with validated tax_type_id in taxes payload succeeds and excludes taxes from item columns', function () {
    $taxType = \App\Models\TaxType::factory()->create([
        'company_id' => 1,
    ]);

    $item = [
        'name' => 'Item with Tax Type',
        'price' => 200,
        'taxes' => [
            [
                'tax_type_id' => $taxType->id,
                'amount' => 10,
                'percent' => 5,
                'name' => 'VAT',
            ],
        ],
    ];

    $response = postJson('api/v1/items', $item);

    $response->assertOk();
    $this->assertDatabaseHas('items', [
        'name' => 'Item with Tax Type',
        'price' => 200,
        'company_id' => 1,
    ]);
    $this->assertDatabaseHas('taxes', [
        'item_id' => $response->getData()->data->id,
        'tax_type_id' => $taxType->id,
    ]);
});

test('store validates using a form request', function () {
    $this->assertActionUsesFormRequest(
        ItemsController::class,
        'store',
        ItemsRequest::class
    );
});

test('get item', function () {
    $item = Item::factory()->create();

    $response = getJson("api/v1/items/{$item->id}");

    $response->assertOk();

    $this->assertDatabaseHas('items', [
        'name' => $item['name'],
        'description' => $item['description'],
        'price' => $item['price'],
        'company_id' => $item['company_id'],
    ]);
});

test('update item', function () {
    $item = Item::factory()->create();

    $update_item = Item::factory()->raw([
        'taxes' => [
            Tax::factory()->raw(),
        ],
    ]);

    $response = putJson('api/v1/items/'.$item->id, $update_item);

    $response->assertOk();

    $this->assertDatabaseHas('items', [
        'name' => $update_item['name'],
        'description' => $update_item['description'],
        'price' => $update_item['price'],
        'company_id' => $update_item['company_id'],
    ]);

    $this->assertDatabaseHas('taxes', [
        'item_id' => $item->id,
    ]);
});

test('update item is denied when the header selects another company', function () {
    $user = User::find(1);
    $initialCompany = $user->companies()->first();
    $secondCompany = \App\Models\Company::factory()->create();
    $secondCompany->setupDefaultData();
    $user->companies()->attach($secondCompany->id);
    \Silber\Bouncer\BouncerFacade::scope()->to($secondCompany->id);
    $user->assign('super admin');

    $item = Item::factory()->create([
        'company_id' => $initialCompany->id,
    ]);

    $this->withHeaders([
        'company' => $secondCompany->id,
    ]);

    $updateItem = [
        'name' => 'Updated Name',
        'price' => 150,
        'description' => 'Updated Desc',
        'company_id' => $secondCompany->id,
    ];

    $response = putJson('api/v1/items/'.$item->id, $updateItem);
    $response->assertForbidden();

    // Denied outright, so nothing about the row changes.
    $this->assertDatabaseHas('items', [
        'id' => $item->id,
        'company_id' => $initialCompany->id,
        'name' => $item->name,
    ]);
});

// The original test's real guard: a client must never move an item to another company by
// sending company_id in the body. Cross-company writes are now refused by active-company
// equality, so the same guarantee is asserted where the update is otherwise permitted. The
// 200 below is also the positive control proving the denial above is tenant-driven.
test('update item ignores a forged company_id and keeps the original company', function () {
    $user = User::find(1);
    $initialCompany = $user->companies()->first();
    $secondCompany = \App\Models\Company::factory()->create();
    $secondCompany->setupDefaultData();
    $user->companies()->attach($secondCompany->id);

    $item = Item::factory()->create([
        'company_id' => $initialCompany->id,
    ]);

    $response = putJson('api/v1/items/'.$item->id, [
        'name' => 'Updated Name',
        'price' => 150,
        'description' => 'Updated Desc',
        'company_id' => $secondCompany->id,
    ]);

    $response->assertOk();

    $this->assertDatabaseHas('items', [
        'id' => $item->id,
        'company_id' => $initialCompany->id,
        'name' => 'Updated Name',
    ]);
});

test('update validates using a form request', function () {
    $this->assertActionUsesFormRequest(
        ItemsController::class,
        'update',
        ItemsRequest::class
    );
});

test('delete multiple items', function () {
    $items = Item::factory()->count(5)->create();

    $data = [
        'ids' => $items->pluck('id'),
    ];

    postJson("/api/v1/items/delete", $data)->assertOk();

    foreach ($items as $item) {
        $this->assertModelMissing($item);
    }
});

test('search items', function () {
    $filters = [
        'page' => 1,
        'limit' => 15,
        'search' => 'doe',
        'price' => 6,
        'unit' => 'kg',
    ];

    $queryString = http_build_query($filters, '', '&');

    $response = getJson('api/v1/items?'.$queryString);

    $response->assertOk();
});
