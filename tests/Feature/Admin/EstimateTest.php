<?php

use App\Http\Controllers\V1\Admin\Estimate\EstimatesController;
use App\Http\Controllers\V1\Admin\Estimate\SendEstimateController;
use App\Http\Requests\DeleteEstimatesRequest;
use App\Http\Requests\EstimatesRequest;
use App\Http\Requests\SendEstimatesRequest;
use App\Mail\SendEstimateMail;
use App\Models\CustomField;
use App\Models\Estimate;
use App\Models\EstimateItem;
use App\Models\Tax;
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

test('get estimates', function () {
    $response = getJson('api/v1/estimates?page=1');

    $response->assertOk();
});

test('create estimate', function () {
    $estimate = Estimate::factory()->raw([
        'use_custom_number' => true,
        'estimate_number' => 'EST-000006',
        'items' => [
            array_merge(EstimateItem::factory()->raw(), [
                'taxes' => [
                    [
                        'tax_type_id' => 0,
                        'amount' => null,
                    ],
                ],
            ]),
        ],
        'taxes' => [
            Tax::factory()->raw(),
        ],
    ]);

    postJson('api/v1/estimates', $estimate)
        ->assertStatus(201);

    $this->assertDatabaseHas('estimates', [
        'template_name' => $estimate['template_name'],
        'estimate_number' => $estimate['estimate_number'],
        'discount_type' => $estimate['discount_type'],
        'customer_id' => $estimate['customer_id'],
        'notes' => $estimate['notes'],
    ]);
});

test('store validates using a form request', function () {
    $this->assertActionUsesFormRequest(
        EstimatesController::class,
        'store',
        EstimatesRequest::class
    );
});

test('update estimate', function () {
    $estimate = Estimate::factory()
        ->hasItems(1)
        ->hasTaxes(1)
        ->create([
            'estimate_date' => '1988-07-18',
            'expiry_date' => '1988-08-18',
        ]);

    $estimate2 = Estimate::factory()->raw([
        'items' => [
            EstimateItem::factory()->raw([
                'estimate_id' => $estimate->id
            ]),
        ],
        'taxes' => [
            Tax::factory()->raw([
                'tax_type_id' => $estimate->taxes[0]->tax_type_id,
            ]),
        ],
    ]);

    $response = putJson('api/v1/estimates/'.$estimate->id, $estimate2);

    $this->assertDatabaseHas('estimates', [
        'template_name' => $estimate2['template_name'],
        'estimate_number' => $estimate2['estimate_number'],
        'discount_type' => $estimate2['discount_type'],
        'customer_id' => $estimate2['customer_id'],
        'notes' => $estimate2['notes'],
    ]);

    $this->assertDatabaseHas('estimate_items', [
        'estimate_id' => $estimate2['items'][0]['estimate_id'],
    ]);

    $response->assertStatus(200);
});

test('update validates using a form request', function () {
    $this->assertActionUsesFormRequest(
        EstimatesController::class,
        'update',
        EstimatesRequest::class
    );
});

test('search estimates', function () {
    $filters = [
        'page' => 1,
        'limit' => 15,
        'search' => 'doe',
        'from_date' => '2020-07-18',
        'to_date' => '2020-07-20',
        'estimate_number' => '000003',
    ];

    $queryString = http_build_query($filters, '', '&');

    $response = getJson('api/v1/estimates?'.$queryString);

    $response->assertStatus(200);
});

test('send estimate using a form request', function () {
    $this->assertActionUsesFormRequest(
        SendEstimateController::class,
        '__invoke',
        SendEstimatesRequest::class
    );
});

test('send estimate to customer', function () {
    Mail::fake();

    $estimate = Estimate::factory()->create([
        'estimate_date' => '1988-07-18',
        'expiry_date' => '1988-08-18',
    ]);

    $data = [
        'subject' => 'test',
        'body' => 'test',
        'from' => 'john@example.com',
        'to' => 'doe@example.com',
    ];

    postJson("api/v1/estimates/{$estimate->id}/send", $data)
        ->assertStatus(200)
        ->assertJson([
            'success' => true,
        ]);

    Mail::assertSent(SendEstimateMail::class);
});

test('estimate mark as accepted', function () {
    $estimate = Estimate::factory()->create([
        'status' => Estimate::STATUS_SENT,
        'estimate_date' => '1988-07-18',
        'expiry_date' => '1988-08-18',
    ]);

    $data = [
        'status' => Estimate::STATUS_ACCEPTED,
    ];

    $response = postJson("api/v1/estimates/{$estimate->id}/status", $data);

    $response
        ->assertOk()
        ->assertJson([
            'success' => true,
        ]);

    $estimate2 = Estimate::find($estimate->id);
    $this->assertEquals($estimate2->status, Estimate::STATUS_ACCEPTED);
});

test('estimate mark as rejected', function () {
    $estimate = Estimate::factory()->create([
        'status' => Estimate::STATUS_SENT,
        'estimate_date' => '1988-07-18',
        'expiry_date' => '1988-08-18',
    ]);

    $data = [
        'status' => Estimate::STATUS_REJECTED,
    ];

    $response = postJson("api/v1/estimates/{$estimate->id}/status", $data);

    $response
        ->assertOk()
        ->assertJson([
            'success' => true,
        ]);

    $estimate2 = Estimate::find($estimate->id);
    $this->assertEquals($estimate2->status, Estimate::STATUS_REJECTED);
});

test('create invoice from estimate', function () {
    $estimateData = Estimate::factory()->raw([
        'estimate_number' => 'EST-000006',
        'tax_per_item' => 'YES',
        'items' => [
            EstimateItem::factory()->raw([
                'taxes' => [Tax::factory()->raw()],
            ]),
        ],
    ]);

    $estimateResponse = postJson('api/v1/estimates', $estimateData)
        ->assertStatus(201);

    $estimateId = $estimateResponse->json('data.id');

    $response = postJson("api/v1/estimates/{$estimateId}/convert-to-invoice")
        ->assertStatus(200);

    $this->assertDatabaseHas('invoices', [
        'customer_id' => $estimateData['customer_id'],
    ]);

    $invoiceId = $response->json('data.id');
    $this->assertDatabaseHas('invoice_items', [
        'invoice_id' => $invoiceId,
        'name' => $estimateData['items'][0]['name'],
    ]);
});

test('delete multiple estimates using a form request', function () {
    $this->assertActionUsesFormRequest(
        EstimatesController::class,
        'delete',
        DeleteEstimatesRequest::class
    );
});

test('delete multiple estimates', function () {
    $estimates = Estimate::factory()
        ->count(3)
        ->create([
            'estimate_date' => '1988-07-18',
            'expiry_date' => '1988-08-18',
        ]);

    $ids = $estimates->pluck('id');

    $data = [
        'ids' => $ids,
    ];

    $response = postJson('api/v1/estimates/delete', $data);

    $response
        ->assertStatus(200)
        ->assertJson([
            'success' => true,
        ]);

    foreach ($estimates as $estimate) {
        $this->assertModelMissing($estimate);
    }
});

test('get estimate templates', function () {
    getJson('api/v1/estimates/templates')->assertStatus(200);
});

test('create estimate with tax per item', function () {
    $estimate = Estimate::factory()->raw([
        'use_custom_number' => true,
        'estimate_number' => 'EST-000006',
        'tax_per_item' => 'YES',
        'items' => [
            EstimateItem::factory()->raw([
                'taxes' => [Tax::factory()->raw()],
            ]),
            EstimateItem::factory()->raw([
                'taxes' => [Tax::factory()->raw()],
            ]),
        ],
    ]);

    postJson('api/v1/estimates', $estimate)
        ->assertStatus(201);

    $this->assertDatabaseHas('estimates', [
        'template_name' => $estimate['template_name'],
        'estimate_number' => $estimate['estimate_number'],
        'discount_type' => $estimate['discount_type'],
        'customer_id' => $estimate['customer_id'],
        'notes' => $estimate['notes'],
    ]);

    $this->assertDatabaseHas('estimate_items', [
        'name' => $estimate['items'][0]['name'],
    ]);

    $this->assertDatabaseHas('taxes', [
        'tax_type_id' => $estimate['items'][0]['taxes'][0]['tax_type_id']
    ]);
});

test('create estimate with EUR currency', function () {
    $estimate = Estimate::factory()
        ->raw([
            'discount_type' => 'fixed',
            'discount_val' => 20,
            'sub_total' => 200,
            'total' => 189,
            'tax' => 9,
            'exchange_rate' => 86.403538,
            'base_discount_val' => 1728.07,
            'base_sub_total' => 17280.71,
            'base_total' => 16330.27,
            'base_tax' => 777.63,
            'taxes' => [Tax::factory()->raw([
                'amount' => 9,
                'percent' => 5,
                'exchange_rate' => 86.403538,
                'base_amount' => 777.63,
            ])],
            'items' => [EstimateItem::factory()->raw([
                'discount_type' => 'fixed',
                'quantity' => 1,
                'discount' => 0,
                'discount_val' => 0,
                'price' => 200,
                'tax' => 0,
                'total' => 200,
                'exchange_rate' => 86.403538,
                'base_discount_val' => 0,
                'base_price' => 17280.71,
                'base_tax' => 777.63,
                'base_total' => 17280.71,
            ])],
        ]);

    $response = postJson('api/v1/estimates', $estimate)->assertStatus(201);

    $this->assertDatabaseHas('estimates', [
        'template_name' => $estimate['template_name'],
        'estimate_number' => $estimate['estimate_number'],
        'discount_type' => $estimate['discount_type'],
        'customer_id' => $estimate['customer_id'],
        'notes' => $estimate['notes'],
    ]);

    $this->assertDatabaseHas('taxes', [
        'tax_type_id' => $estimate['taxes'][0]['tax_type_id'],
        'amount' => $estimate['tax']
    ]);

    $this->assertDatabaseHas('estimate_items', [
        'item_id' => $estimate['items'][0]['item_id'],
        'name' => $estimate['items'][0]['name']
    ]);
});

test('update estimate with EUR currency', function () {
    $estimate = Estimate::factory()
        ->hasItems(1)
        ->hasTaxes(1)
        ->create([
            'estimate_date' => '1988-07-18',
            'expiry_date' => '1988-08-18',
        ]);

    $estimate2 = Estimate::factory()
        ->raw([
            'id' => $estimate->id,
            'discount_type' => 'fixed',
            'discount_val' => 20,
            'sub_total' => 200,
            'total' => 189,
            'tax' => 9,
            'exchange_rate' => 86.403538,
            'base_discount_val' => 1728.07076,
            'base_sub_total' => 17280.7076,
            'base_total' => 16330.268682,
            'base_tax' => 777.631842,
            'taxes' => [Tax::factory()->raw([
                'tax_type_id' => $estimate->taxes[0]->tax_type_id,
                'amount' => 9,
                'percent' => 5,
                'exchange_rate' => 86.403538,
                'base_amount' => 777.631842,
            ])],
            'items' => [EstimateItem::factory()->raw([
                'estimate_id' => $estimate->id,
                'discount_type' => 'fixed',
                'quantity' => 1,
                'discount' => 0,
                'discount_val' => 0,
                'price' => 200,
                'tax' => 0,
                'total' => 200,
                'exchange_rate' => 86.403538,
                'base_discount_val' => 0,
                'base_price' => 17280.7076,
                'base_tax' => 777.631842,
                'base_total' => 17280.7076,
            ])],
        ]);

    $response = putJson('api/v1/estimates/'.$estimate->id, $estimate2);

    $this->assertDatabaseHas('estimates', [
        'id' => $estimate['id'],
        'template_name' => $estimate2['template_name'],
        'estimate_number' => $estimate2['estimate_number'],
        'discount_type' => $estimate2['discount_type'],
        'discount_val' => $estimate2['discount_val'],
        'sub_total' => $estimate2['sub_total'],
        'discount' => $estimate2['discount'],
        'customer_id' => $estimate2['customer_id'],
        'total' => $estimate2['total'],
        'tax' => $estimate2['tax'],
        'exchange_rate' => $estimate2['exchange_rate'],
        'base_discount_val' => $estimate2['base_discount_val'],
        'base_sub_total' => $estimate2['base_sub_total'],
        'base_total' => $estimate2['base_total'],
        'base_tax' => $estimate2['base_tax'],
    ]);

    $this->assertDatabaseHas('estimate_items', [
        'estimate_id' => $estimate2['items'][0]['estimate_id'],
        'exchange_rate' => $estimate2['items'][0]['exchange_rate'],
        'base_price' => $estimate2['items'][0]['base_price'],
        'base_discount_val' => $estimate2['items'][0]['base_discount_val'],
        // Item base tax is derived from the item's scalar tax, not the document tax.
        'base_tax' => 0,
        'base_total' => $estimate2['items'][0]['base_total'],
    ]);

    $response->assertStatus(200);
});

test('show estimate loads tax type for taxes', function () {
    $taxType = \App\Models\TaxType::factory()->create(['type' => 'MODULE']);
    $customer = \App\Models\Customer::factory()->create();
    $customer->addresses()->create([
        'name' => 'Billing Address',
        'type' => 'billing',
    ]);
    $customer->addresses()->create([
        'name' => 'Shipping Address',
        'type' => 'shipping',
    ]);
    $estimate = Estimate::factory()->create([
        'customer_id' => $customer->id,
    ]);
    \App\Models\Tax::factory()->create([
        'estimate_id' => $estimate->id,
        'tax_type_id' => $taxType->id,
    ]);
    $item = \App\Models\EstimateItem::factory()->create([
        'estimate_id' => $estimate->id,
    ]);
    \App\Models\Tax::factory()->create([
        'estimate_id' => $estimate->id,
        'estimate_item_id' => $item->id,
        'tax_type_id' => $taxType->id,
    ]);

    $response = getJson("api/v1/estimates/{$estimate->id}");

    $response->assertOk()
        ->assertJsonPath('data.taxes.0.type', 'MODULE')
        ->assertJsonPath('data.items.0.taxes.0.type', 'MODULE')
        ->assertJsonStructure([
            'data' => [
                'customer' => [
                    'billing',
                    'shipping',
                    'currency',
                    'company',
                ],
                'items' => [
                    '*' => [
                        'taxes',
                        'fields',
                    ],
                ],
            ],
        ]);
});

test('show estimate with document-level custom fields loads custom field definition', function () {
    $estimate = Estimate::factory()->create();
    $customField = CustomField::factory()->create([
        'company_id' => $estimate->company_id,
    ]);
    $estimate->fields()->create([
        'custom_field_id' => $customField->id,
        'company_id' => $estimate->company_id,
        'type' => 'string',
        'string_answer' => 'Estimate custom value',
    ]);

    $response = getJson("api/v1/estimates/{$estimate->id}");
    $response->assertOk();
    $fields = $response->json('data.fields');
    expect($fields)->toHaveCount(1);
    expect($fields[0]['custom_field']['id'])->toBe($customField->id);
    expect($fields[0]['company']['id'])->toBe($estimate->company_id);
});

test('preview estimate pdf loads line item taxes under strict mode when tax_per_item is YES', function () {
    $user = User::find(1);
    $company = $user->companies()->first();
    $customer = \App\Models\Customer::factory()->create([
        'company_id' => $company->id,
    ]);
    $taxType = \App\Models\TaxType::factory()->create([
        'company_id' => $company->id,
    ]);

    $estimate = Estimate::factory()->create([
        'company_id' => $company->id,
        'customer_id' => $customer->id,
        'tax_per_item' => 'YES',
    ]);

    $item1 = EstimateItem::factory()->create([
        'company_id' => $company->id,
        'estimate_id' => $estimate->id,
    ]);
    $item1->taxes()->create([
        'company_id' => $company->id,
        'tax_type_id' => $taxType->id,
        'amount' => 10,
        'percent' => 10,
        'name' => 'VAT',
    ]);

    $item2 = EstimateItem::factory()->create([
        'company_id' => $company->id,
        'estimate_id' => $estimate->id,
    ]);
    $item2->taxes()->create([
        'company_id' => $company->id,
        'tax_type_id' => $taxType->id,
        'amount' => 20,
        'percent' => 10,
        'name' => 'VAT',
    ]);

    $response = $this->get("/estimates/pdf/{$estimate->unique_hash}?preview=true");
    $response->assertOk();
});

// [cftg-3][1.3] Red before fix (base bff507c7): estimates currently persist foreign ids.
test('estimate create rejects foreign custom-field ids with zero surviving rows', function () {
    $company = \App\Models\User::find(1)->companies()->first();
    $foreign = \App\Models\Company::create([
        'name' => 'CFTG Foreign Est Co', 'owner_id' => \App\Models\User::find(1)->id,
        'slug' => 'cftg-foreign-est', 'unique_hash' => 'cftg-foreign-est-hash',
    ]);
    $foreignField = \App\Models\CustomField::factory()->create(['company_id' => $foreign->id, 'model_type' => 'Estimate', 'type' => 'Input']);
    $ownField = \App\Models\CustomField::factory()->create(['company_id' => $company->id, 'model_type' => 'Estimate', 'type' => 'Input']);

    $estimate = \App\Models\Estimate::factory()->raw([
        'items' => [
            [...\App\Models\EstimateItem::factory()->raw(), 'index' => 0, 'custom_fields' => [['id' => $foreignField->id, 'value' => 'item foreign']]],
        ],
        'taxes' => [[...\App\Models\Tax::factory()->raw(), 'DASHBOARD' => true]],
        'customFields' => [['id' => $ownField->id, 'value' => 'own'], ['id' => $foreignField->id, 'value' => 'foreign']],
    ]);

    $this->postJson('api/v1/estimates', $estimate)
        ->assertUnprocessable()
        ->assertJsonValidationErrors('customFields');

    expect(\App\Models\CustomFieldValue::whereIn('custom_field_id', [$ownField->id, $foreignField->id])->exists())->toBeFalse()
        ->and(\App\Models\Estimate::where('estimate_number', $estimate['estimate_number'])->exists())->toBeFalse();
});

test('estimate create rejects foreign document custom-field ids separately from item fields', function () {
    $company = \App\Models\User::find(1)->companies()->first();
    $foreign = \App\Models\Company::create([
        'name' => 'CFTG Foreign EstDocument Co', 'owner_id' => \App\Models\User::find(1)->id,
        'slug' => 'cftg-foreign-estdocument', 'unique_hash' => 'cftg-foreign-estdocument-hash',
    ]);
    $foreignField = \App\Models\CustomField::factory()->create(['company_id' => $foreign->id, 'model_type' => 'Estimate', 'type' => 'Input']);
    $ownField = \App\Models\CustomField::factory()->create(['company_id' => $company->id, 'model_type' => 'Estimate', 'type' => 'Input']);
    $estimate = \App\Models\Estimate::factory()->raw([
        'company_id' => $company->id,
        'items' => [[...\App\Models\EstimateItem::factory()->raw(), 'index' => 0]],
        'taxes' => [[...\App\Models\Tax::factory()->raw(), 'DASHBOARD' => true]],
        'customFields' => [['id' => $ownField->id, 'value' => 'own'], ['id' => $foreignField->id, 'value' => 'foreign']],
    ]);
    $before = [
        'estimates' => \App\Models\Estimate::where('company_id', $company->id)->count(),
        'items' => \App\Models\EstimateItem::where('company_id', $company->id)->count(),
        'values' => \App\Models\CustomFieldValue::count(),
    ];

    $this->postJson('api/v1/estimates', $estimate)
        ->assertUnprocessable()
        ->assertJsonValidationErrors('customFields');

    expect(\App\Models\Estimate::where('company_id', $company->id)->count())->toBe($before['estimates'])
        ->and(\App\Models\EstimateItem::where('company_id', $company->id)->count())->toBe($before['items'])
        ->and(\App\Models\CustomFieldValue::count())->toBe($before['values'])
        ->and(\App\Models\CustomFieldValue::whereIn('custom_field_id', [$ownField->id, $foreignField->id])->exists())->toBeFalse();
});

test('estimate updateCustomFields rejects foreign id and still saves own id', function () {
    $company = \App\Models\User::find(1)->companies()->first();
    $foreign = \App\Models\Company::create([
        'name' => 'CFTG Foreign EstUpd Co', 'owner_id' => \App\Models\User::find(1)->id,
        'slug' => 'cftg-foreign-estupd', 'unique_hash' => 'cftg-foreign-estupd-hash',
    ]);
    $foreignField = \App\Models\CustomField::factory()->create(['company_id' => $foreign->id, 'model_type' => 'Estimate', 'type' => 'Input']);
    $ownField = \App\Models\CustomField::factory()->create(['company_id' => $company->id, 'model_type' => 'Estimate', 'type' => 'Input']);
    $estimate = \App\Models\Estimate::factory()->create(['company_id' => $company->id]);

    $thrown = null;

    try {
        $estimate->updateCustomFields([['id' => $foreignField->id, 'value' => 'z']]);
    } catch (\Illuminate\Validation\ValidationException $e) {
        $thrown = $e;
    }

    expect($thrown)->not->toBeNull()
        ->and(\App\Models\CustomFieldValue::where('custom_field_id', $foreignField->id)->exists())->toBeFalse();

    $estimate->updateCustomFields([['id' => $ownField->id, 'value' => 'valid own']]);
    expect(\App\Models\CustomFieldValue::where('custom_field_id', $ownField->id)->exists())->toBeTrue();
});
