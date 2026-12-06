<?php

use App\Http\Controllers\V1\Admin\RecurringInvoice\RecurringInvoiceController;
use App\Http\Requests\RecurringInvoiceRequest;
use App\Models\CustomField;
use App\Models\InvoiceItem;
use App\Models\RecurringInvoice;
use App\Models\User;
use Carbon\Carbon;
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

test('get recurring invoices', function () {
    RecurringInvoice::factory()->create();

    getJson('api/v1/recurring-invoices?page=1')
        ->assertOk();
});

test('store user using a form request', function () {
    $this->assertActionUsesFormRequest(
        RecurringInvoiceController::class,
        'store',
        RecurringInvoiceRequest::class
    );
});

test('store recurring invoice', function () {
    $recurringInvoice = RecurringInvoice::factory()->raw();
    $recurringInvoice['items'] = [
        InvoiceItem::factory()->raw()
    ];

    postJson('api/v1/recurring-invoices', $recurringInvoice)
        ->assertStatus(201);

    $recurringInvoice = collect($recurringInvoice)
        ->only([
            'frequency',
        ])
        ->toArray();

    $this->assertDatabaseHas('recurring_invoices', $recurringInvoice);
});

test('store recurring invoice with extra frontend store fields succeeds without mass assignment exception', function () {
    $taxType = \App\Models\TaxType::factory()->create();
    $recurringInvoice = RecurringInvoice::factory()->raw([
        'customFields' => [],
        'selectedNote' => null,
        'selectedFrequency' => ['label' => 'Weekly', 'value' => '7 days'],
        'invoice_template_id' => 1,
    ]);
    $recurringInvoice['items'] = [
        array_merge(InvoiceItem::factory()->raw(), [
            'title' => 'Item title',
            'totalTax' => 0,
            'totalSimpleTax' => 0,
            'totalCompoundTax' => 0,
            'sub_total' => 100,
            'sales_tax_type' => null,
            'sales_tax_address_type' => null,
            'taxes' => [
                array_merge(\App\Models\Tax::factory()->raw([
                    'tax_type_id' => $taxType->id,
                ]), [
                    'type' => 'GENERAL',
                    'collective_tax' => 0,
                ]),
            ],
        ])
    ];

    postJson('api/v1/recurring-invoices', $recurringInvoice)
        ->assertStatus(201);
});

test('get recurring invoice', function () {
    $taxType = \App\Models\TaxType::factory()->create(['type' => 'MODULE']);
    $customer = \App\Models\Customer::factory()->create();
    $customer->addresses()->create([
        'name' => 'Billing Address',
        'type' => 'billing',
    ]);
    $recurringInvoice = RecurringInvoice::factory()->create([
        'customer_id' => $customer->id,
    ]);
    $item = \App\Models\InvoiceItem::factory()->create([
        'recurring_invoice_id' => $recurringInvoice->id,
    ]);
    \App\Models\Tax::factory()->create([
        'recurring_invoice_id' => $recurringInvoice->id,
        'invoice_item_id' => $item->id,
        'tax_type_id' => $taxType->id,
    ]);

    $response = getJson("api/v1/recurring-invoices/{$recurringInvoice->id}")
        ->assertOk()
        ->assertJsonPath('data.items.0.taxes.0.type', 'MODULE')
        ->assertJsonStructure([
            'data' => [
                'customer' => [
                    'billing',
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

    if ($recurringInvoice->creator_id !== null) {
        expect($response->json('data.creator.id'))->toBe($recurringInvoice->creator_id);
    }
});

test('update user using a form request', function () {
    $this->assertActionUsesFormRequest(
        RecurringInvoiceController::class,
        'update',
        RecurringInvoiceRequest::class
    );
});

test('update recurring invoice', function () {
    $taxType = \App\Models\TaxType::factory()->create();
    $recurringInvoice = RecurringInvoice::factory()->create();
    $recurringInvoice['items'] = [
        InvoiceItem::factory()->raw()
    ];

    $new_recurringInvoice = RecurringInvoice::factory()->raw();
    $new_recurringInvoice['items'] = [
        array_merge(InvoiceItem::factory()->raw(), [
            'taxes' => [
                array_merge(\App\Models\Tax::factory()->raw([
                    'tax_type_id' => $taxType->id,
                ]), [
                    'type' => 'GENERAL',
                    'tax_type' => [
                        'id' => $taxType->id,
                        'name' => $taxType->name,
                        'percent' => $taxType->percent,
                    ],
                    'collective_tax' => 0,
                ]),
            ],
        ])
    ];

    putJson("api/v1/recurring-invoices/{$recurringInvoice->id}", $new_recurringInvoice)
        ->assertOk();

    $new_recurringInvoice = collect($new_recurringInvoice)
        ->only([
            'frequency',
        ])
        ->toArray();

    $this->assertDatabaseHas('recurring_invoices', $new_recurringInvoice);
});

test('delete multiple recurring invoice', function () {
    $recurringInvoices = RecurringInvoice::factory()->count(3)->create();

    $data = [
        'ids' => $recurringInvoices->pluck('id'),
    ];

    postJson('api/v1/recurring-invoices/delete', $data)
        ->assertOk()
        ->assertJson([
            'success' => true,
        ]);

    foreach ($recurringInvoices as $recurringInvoice) {
        $this->assertModelMissing($recurringInvoice);
    }
});

test('delete recurring invoices uses a form request', function () {
    $this->assertActionUsesFormRequest(
        \App\Http\Controllers\V1\Admin\RecurringInvoice\RecurringInvoiceController::class,
        'delete',
        \App\Http\Requests\DeleteRecurringInvoicesRequest::class
    );
});

test('delete multiple recurring invoices rejects invalid payload', function () {
    postJson('api/v1/recurring-invoices/delete', [])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['ids']);

    postJson('api/v1/recurring-invoices/delete', ['ids' => [99999]])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['ids.0']);

    $recurringInvoice = RecurringInvoice::factory()->create();
    postJson('api/v1/recurring-invoices/delete', ['ids' => [$recurringInvoice->id, $recurringInvoice->id]])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['ids.0', 'ids.1']);

    postJson('api/v1/recurring-invoices/delete', ['ids' => [[$recurringInvoice->id]]])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['ids.0']);
});

test('calculate frequency for recurring invoice', function () {
    $data = [
        'frequency' => '* * 2 * *',
        'starts_at' => Carbon::now()->format('Y-m-d')
    ];

    $queryString = http_build_query($data, '', '&');

    getJson("api/v1/recurring-invoice-frequency?".$queryString)
        ->assertOk();
});

test('show recurring invoice with document-level custom fields loads custom field definition', function () {
    $recurringInvoice = RecurringInvoice::factory()->create();
    $customField = CustomField::factory()->create([
        'company_id' => $recurringInvoice->company_id,
    ]);
    $recurringInvoice->fields()->create([
        'custom_field_id' => $customField->id,
        'company_id' => $recurringInvoice->company_id,
        'type' => 'string',
        'string_answer' => 'Recurring invoice custom value',
    ]);

    $response = getJson("api/v1/recurring-invoices/{$recurringInvoice->id}");
    $response->assertOk();
    $fields = $response->json('data.fields');
    expect($fields)->toHaveCount(1);
    expect($fields[0]['custom_field']['id'])->toBe($customField->id);
    expect($fields[0]['company']['id'])->toBe($recurringInvoice->company_id);
});

test('show recurring invoice with multiple generated invoices loads without lazy loading violations under strict mode', function () {
    $recurringInvoice = RecurringInvoice::factory()->create();
    $invoice1 = \App\Models\Invoice::factory()->create([
        'recurring_invoice_id' => $recurringInvoice->id,
        'company_id' => $recurringInvoice->company_id,
        'customer_id' => $recurringInvoice->customer_id,
    ]);
    $invoice2 = \App\Models\Invoice::factory()->create([
        'recurring_invoice_id' => $recurringInvoice->id,
        'company_id' => $recurringInvoice->company_id,
        'customer_id' => $recurringInvoice->customer_id,
    ]);

    $taxType = \App\Models\TaxType::factory()->create(['company_id' => $recurringInvoice->company_id]);
    $tax = \App\Models\Tax::factory()->create([
        'invoice_id' => $invoice1->id,
        'tax_type_id' => $taxType->id,
        'invoice_item_id' => null,
    ]);

    $response = getJson("api/v1/recurring-invoices/{$recurringInvoice->id}");
    $response->assertOk();
    $invoices = $response->json('data.invoices');
    expect($invoices)->toHaveCount(2);
    expect($invoices[0]['taxes'][0]['id'])->toBe($tax->id);
    if ($recurringInvoice->creator_id !== null) {
        expect($response->json('data.creator.id'))->toBe($recurringInvoice->creator_id);
    }
});

// [cftg-3][1.5] Red before fix (base bff507c7): recurring create stores fields before the
// addCustomFields throw, and createFromPayload is unwrapped — partial rows survive today.
test('recurring invoice create rejects foreign custom-field ids with no partial document', function () {
    $company = \App\Models\User::find(1)->companies()->first();
    $foreign = \App\Models\Company::create([
        'name' => 'CFTG Foreign Rec Co', 'owner_id' => \App\Models\User::find(1)->id,
        'slug' => 'cftg-foreign-rec', 'unique_hash' => 'cftg-foreign-rec-hash',
    ]);
    $foreignField = \App\Models\CustomField::factory()->create(['company_id' => $foreign->id, 'model_type' => 'RecurringInvoice', 'type' => 'Input']);
    $ownField = \App\Models\CustomField::factory()->create(['company_id' => $company->id, 'model_type' => 'RecurringInvoice', 'type' => 'Input']);

    $recurring = \App\Models\RecurringInvoice::factory()->raw([
        'items' => [\App\Models\InvoiceItem::factory()->raw()],
        'customFields' => [['id' => $ownField->id, 'value' => 'own'], ['id' => $foreignField->id, 'value' => 'foreign']],
    ]);

    $before = \App\Models\RecurringInvoice::whereCompany($company->id)->count();

    $this->postJson('api/v1/recurring-invoices', $recurring)
        ->assertUnprocessable()
        ->assertJsonValidationErrors('customFields');

    expect(\App\Models\CustomFieldValue::whereIn('custom_field_id', [$ownField->id, $foreignField->id])->exists())->toBeFalse()
        ->and(\App\Models\RecurringInvoice::whereCompany($company->id)->count())->toBe($before);
});

test('recurring updateCustomFields rejects foreign id and still saves own id', function () {
    $company = \App\Models\User::find(1)->companies()->first();
    $foreign = \App\Models\Company::create([
        'name' => 'CFTG Foreign RecUpd Co', 'owner_id' => \App\Models\User::find(1)->id,
        'slug' => 'cftg-foreign-recupd', 'unique_hash' => 'cftg-foreign-recupd-hash',
    ]);
    $foreignField = \App\Models\CustomField::factory()->create(['company_id' => $foreign->id, 'model_type' => 'RecurringInvoice', 'type' => 'Input']);
    $ownField = \App\Models\CustomField::factory()->create(['company_id' => $company->id, 'model_type' => 'RecurringInvoice', 'type' => 'Input']);
    $recurring = \App\Models\RecurringInvoice::factory()->create(['company_id' => $company->id]);

    $thrown = null;

    try {
        $recurring->updateCustomFields([['id' => $foreignField->id, 'value' => 'z']]);
    } catch (\Illuminate\Validation\ValidationException $e) {
        $thrown = $e;
    }

    expect($thrown)->not->toBeNull()
        ->and(\App\Models\CustomFieldValue::where('custom_field_id', $foreignField->id)->exists())->toBeFalse();

    $recurring->updateCustomFields([['id' => $ownField->id, 'value' => 'valid own']]);
    expect(\App\Models\CustomFieldValue::where('custom_field_id', $ownField->id)->exists())->toBeTrue();
});
