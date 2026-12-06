<?php

use App\Http\Controllers\V1\Admin\Invoice\InvoicesController;
use App\Http\Requests\InvoicesRequest;
use App\Mail\SendInvoiceMail;
use App\Models\CustomField;
use App\Models\Invoice;
use App\Models\InvoiceItem;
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

test('testGetInvoices', function () {
    $response = getJson('api/v1/invoices?page=1&type=OVERDUE&limit=20');

    $response->assertOk();
});

test('create invoice', function () {
    $invoice = Invoice::factory()
        ->raw([
            'use_custom_number' => true,
            'taxes' => [Tax::factory()->raw()],
            'items' => [InvoiceItem::factory()->raw()],
        ]);

    $response = postJson('api/v1/invoices', $invoice);

    $response->assertCreated();

    $this->assertDatabaseHas('invoices', [
        'template_name' => $invoice['template_name'],
        'invoice_number' => $invoice['invoice_number'],
        'customer_id' => $invoice['customer_id'],
    ]);

    $this->assertDatabaseHas('invoice_items', [
        'item_id' => $invoice['items'][0]['item_id'],
        'name' => $invoice['items'][0]['name']
    ]);
});

test('create invoice persists custom fields without mass assigning transport data', function () {
    $customField = CustomField::factory()->create([
        'company_id' => User::find(1)->companies()->first()->id,
        'model_type' => 'Invoice',
        'type' => 'Input',
    ]);
    $invoice = Invoice::factory()->raw([
        'taxes' => [[
            ...Tax::factory()->raw(),
            'DASHBOARD' => true,
        ]],
        'items' => [[
            ...InvoiceItem::factory()->raw(),
            'index' => 0,
        ]],
        'customFields' => [
            [
                'id' => $customField->id,
                'value' => 'Invoice custom value',
            ],
        ],
    ]);

    $response = postJson('api/v1/invoices', $invoice)->assertCreated();
    $createdInvoice = Invoice::findOrFail($response->json('data.id'));

    expect($createdInvoice->fields()
        ->where('custom_field_id', $customField->id)
        ->where('string_answer', 'Invoice custom value')
        ->exists())->toBeTrue();
});

test('create invoice rejects custom field ids owned by another company', function () {
    $ownCompany = User::find(1)->companies()->first();
    $foreignCompany = \App\Models\Company::create([
        'name' => 'Foreign Custom Field Co',
        'owner_id' => User::find(1)->id,
        'slug' => 'foreign-cf-co',
        'unique_hash' => 'foreign-cf-co-hash',
    ]);
    $foreignField = CustomField::factory()->create([
        'company_id' => $foreignCompany->id,
        'model_type' => 'Invoice',
        'type' => 'Input',
    ]);
    $ownField = CustomField::factory()->create([
        'company_id' => $ownCompany->id,
        'model_type' => 'Invoice',
        'type' => 'Input',
    ]);

    // One foreign id in the list must reject the whole request (422 shape).
    $invoice = Invoice::factory()->raw([
        'taxes' => [[
            ...Tax::factory()->raw(),
            'DASHBOARD' => true,
        ]],
        'items' => [[
            ...InvoiceItem::factory()->raw(),
            'index' => 0,
        ]],
        'customFields' => [
            ['id' => $ownField->id, 'value' => 'Valid own value'],
            ['id' => $foreignField->id, 'value' => 'Foreign value'],
        ],
    ]);

    postJson('api/v1/invoices', $invoice)
        ->assertUnprocessable()
        ->assertJsonValidationErrors('customFields');

    expect(\App\Models\CustomFieldValue::where('custom_field_id', $foreignField->id)->exists())
        ->toBeFalse();
    // The transaction rolled back: the invoice row itself was never committed.
    expect(Invoice::where('invoice_number', $invoice['invoice_number'])->exists())->toBeFalse();
});

test('create invoice keeps the JSON validation error shape', function () {
    postJson('api/v1/invoices', ['use_custom_number' => true])
        ->assertUnprocessable()
        ->assertJsonStructure([
            'message',
            'errors',
        ])
        ->assertJsonValidationErrors([
            'invoice_date',
            'customer_id',
            'invoice_number',
            'discount',
            'discount_val',
            'sub_total',
            'total',
            'tax',
            'template_name',
            'items',
        ]);
});

test('create invoice as sent', function () {
    $invoice = Invoice::factory()
        ->raw([
            'use_custom_number' => true,
            'taxes' => [Tax::factory()->raw()],
            'items' => [InvoiceItem::factory()->raw()],
        ]);

    $response = postJson('api/v1/invoices', $invoice);

    $response->assertCreated();

    $this->assertDatabaseHas('invoices', [
        'invoice_number' => $invoice['invoice_number'],
        'customer_id' => $invoice['customer_id'],
        'template_name' => $invoice['template_name'],
    ]);

    $this->assertDatabaseHas('invoice_items', [
        'item_id' => $invoice['items'][0]['item_id'],
        'name' => $invoice['items'][0]['name']
    ]);
});

test('store validates using a form request', function () {
    $this->assertActionUsesFormRequest(
        InvoicesController::class,
        'store',
        InvoicesRequest::class
    );
});

test('update invoice', function () {
    $invoice = Invoice::factory()->create([
        'invoice_date' => '1988-07-18',
        'due_date' => '1988-08-18',
    ]);

    $invoice2 = Invoice::factory()
        ->raw([
            'taxes' => [Tax::factory()->raw()],
            'items' => [InvoiceItem::factory()->raw()],
        ]);

    putJson('api/v1/invoices/'.$invoice->id, $invoice2)->assertOk();

    $this->assertDatabaseHas('invoices', [
        'invoice_number' => $invoice2['invoice_number'],
        'customer_id' => $invoice2['customer_id'],
        'template_name' => $invoice2['template_name'],
    ]);

    $this->assertDatabaseHas('invoice_items', [
        'item_id' => $invoice2['items'][0]['item_id'],
        'name' => $invoice2['items'][0]['name']
    ]);
});

test('update validates using a form request', function () {
    $this->assertActionUsesFormRequest(
        InvoicesController::class,
        'update',
        InvoicesRequest::class
    );
});

test('send invoice to customer', function () {
    Mail::fake();

    $invoices = Invoice::factory()->create([
        'invoice_date' => '1988-07-18',
        'due_date' => '1988-08-18',
    ]);

    $data = [
        'from' => 'john@example.com',
        'to' => 'doe@example.com',
        'subject' => 'email subject',
        'body' => 'email body',
    ];

    $response = postJson('api/v1/invoices/'.$invoices->id.'/send', $data);

    $response
        ->assertOk()
        ->assertJson([
            'success' => true,
        ]);

    $invoice2 = Invoice::find($invoices->id);

    $this->assertEquals($invoice2->status, Invoice::STATUS_SENT);
    Mail::assertSent(SendInvoiceMail::class);
});

test('invoice mark as paid', function () {
    $invoice = Invoice::factory()->create([
        'invoice_date' => '1988-07-18',
        'due_date' => '1988-08-18',
    ]);

    $data = [
        'status' => Invoice::STATUS_COMPLETED,
    ];

    $response = postJson('api/v1/invoices/'.$invoice->id.'/status', $data);

    $response
        ->assertOk()
        ->assertJson([
            'success' => true,
        ]);

    $this->assertEquals(Invoice::find($invoice->id)->paid_status, Invoice::STATUS_PAID);
});

test('invoice mark as sent', function () {
    $invoice = Invoice::factory()->create([
        'invoice_date' => '1988-07-18',
        'due_date' => '1988-08-18',
    ]);

    $data = [
        'status' => Invoice::STATUS_SENT,
    ];

    $response = postJson('api/v1/invoices/'.$invoice->id.'/status', $data);

    $response
        ->assertOk()
        ->assertJson([
            'success' => true,
        ]);

    $this->assertEquals(Invoice::find($invoice->id)->status, Invoice::STATUS_SENT);
});

test('search invoices', function () {
    $filters = [
        'page' => 1,
        'limit' => 15,
        'search' => 'doe',
        'status' => Invoice::STATUS_DRAFT,
        'from_date' => '2019-01-20',
        'to_date' => '2019-01-27',
        'invoice_number' => '000012',
    ];

    $queryString = http_build_query($filters, '', '&');

    $response = getJson('api/v1/invoices?'.$queryString);

    $response->assertOk();
});

test('delete multiple invoices', function () {
    $invoices = Invoice::factory()->count(3)->create([
        'invoice_date' => '1988-07-18',
        'due_date' => '1988-08-18',
    ]);

    $ids = $invoices->pluck('id');

    $data = [
        'ids' => $ids,
    ];

    postJson('api/v1/invoices/delete', $data)
        ->assertOk()
        ->assertJson([
            'success' => true,
        ]);

    foreach ($invoices as $invoice) {
        $this->assertModelMissing($invoice);
    }
});

test('clone invoice', function () {
    $invoices = Invoice::factory()->create([
        'invoice_date' => '1988-07-18',
        'due_date' => '1988-08-18',
    ]);

    postJson("api/v1/invoices/{$invoices->id}/clone")
        ->assertStatus(201);
});

test('create invoice with negative tax', function () {
    $invoice = Invoice::factory()
        ->raw([
            'use_custom_number' => true,
            'taxes' => [Tax::factory()->raw([
                'percent' => -9.99
            ])],
            'items' => [InvoiceItem::factory()->raw()],
        ]);

    $response = postJson('api/v1/invoices', $invoice);

    $response->assertCreated();

    $this->assertDatabaseHas('invoices', [
        'invoice_number' => $invoice['invoice_number'],
        'customer_id' => $invoice['customer_id'],
    ]);

    $this->assertDatabaseHas('invoice_items', [
        'name' => $invoice['items'][0]['name'],
    ]);

    $this->assertDatabaseHas('taxes', [
        'tax_type_id' => $invoice['taxes'][0]['tax_type_id']
    ]);
});

test('create invoice with tax per item', function () {
    $invoice = Invoice::factory()
        ->raw([
                'use_custom_number' => true,
                'tax_per_item' => 'YES',
                'items' => [
                    InvoiceItem::factory()->raw([
                        'taxes' => [Tax::factory()->raw()],
                    ]),
                    InvoiceItem::factory()->raw([
                        'taxes' => [Tax::factory()->raw()],
                    ]),
                ],
            ]);

    $response = postJson('api/v1/invoices', $invoice);

    $response->assertCreated();

    $this->assertDatabaseHas('invoices', [
        'invoice_number' => $invoice['invoice_number'],
        'customer_id' => $invoice['customer_id'],
    ]);

    $this->assertDatabaseHas('invoice_items', [
        'name' => $invoice['items'][0]['name'],
    ]);

    $this->assertDatabaseHas('taxes', [
        'tax_type_id' => $invoice['items'][0]['taxes'][0]['tax_type_id']
    ]);
});

test('create invoice with EUR currency', function () {
    $invoice = Invoice::factory()
        ->raw([
            'use_custom_number' => true,
            'discount_type' => 'fixed',
            'discount_val' => 20,
            'sub_total' => 100,
            'total' => 84,
            'tax' => 4,
            'due_amount' => 84,
            'exchange_rate' => 86.403538,
            'base_discount_val' => 1728.07,
            'base_sub_total' => 8640.35,
            'base_total' => 7257.90,
            'base_tax' => 345.61,
            'base_due_amount' => 7257.90,
            'taxes' => [Tax::factory()->raw([
                'amount' => 4,
                'percent' => 5,
                'base_amount' => 345.61,
            ])],
            'items' => [InvoiceItem::factory()->raw([
                'discount_type' => 'fixed',
                'price' => 100,
                'quantity' => 1,
                'discount' => 0,
                'discount_val' => 0,
                'tax' => 0,
                'total' => 100,
                'base_price' => 8640.35,
                'exchange_rate' => 86.403538,
                'base_discount_val' => 0,
                'base_tax' => 0,
                'base_total' => 8640.35,
            ])],
        ]);

    $response = postJson('api/v1/invoices', $invoice)->assertCreated();

    $this->assertDatabaseHas('invoices', [
        'template_name' => $invoice['template_name'],
        'invoice_number' => $invoice['invoice_number'],
        'customer_id' => $invoice['customer_id'],
    ]);

    $this->assertDatabaseHas('taxes', [
        'tax_type_id' => $invoice['taxes'][0]['tax_type_id'],
        'amount' => $invoice['tax']
    ]);

    $this->assertDatabaseHas('invoice_items', [
        'item_id' => $invoice['items'][0]['item_id'],
        'name' => $invoice['items'][0]['name']
    ]);
});

test('update invoice with EUR currency', function () {
    $invoice = Invoice::factory()
        ->hasItems(1)
        ->hasTaxes(1)
        ->create([
        'invoice_date' => '1988-07-18',
        'due_date' => '1988-08-18',
    ]);

    $invoice2 = Invoice::factory()
        ->raw([
            'id' => $invoice['id'],
            'discount_type' => 'fixed',
            'discount_val' => 20,
            'sub_total' => 100,
            'total' => 84,
            'tax' => 4,
            'due_amount' => 84,
            'exchange_rate' => 86.403538,
            'base_discount_val' => 1728.07,
            'base_sub_total' => 8640.35,
            'base_total' => 7257.897192,
            'base_tax' => 345.614152,
            'base_due_amount' => 7257.897192,
            'taxes' => [Tax::factory()->raw([
                'tax_type_id' => $invoice->taxes[0]->tax_type_id,
                'amount' => 4,
                'percent' => 5,
                'base_amount' => 345.614152,
            ])],
            'items' => [InvoiceItem::factory()->raw([
                'invoice_id' => $invoice->id,
                'discount_type' => 'fixed',
                'price' => 100,
                'quantity' => 1,
                'discount' => 0,
                'discount_val' => 0,
                'tax' => 0,
                'total' => 100,
                'base_price' => 8640.3538,
                'exchange_rate' => 86.403538,
                'base_discount_val' => 0,
                'base_tax' => 0,
                'base_total' => 8640.3538,
            ])],
        ]);

    putJson('api/v1/invoices/'.$invoice->id, $invoice2)->assertOk();

    $this->assertDatabaseHas('invoices', [
        'id' => $invoice['id'],
        'invoice_number' => $invoice2['invoice_number'],
        'sub_total' => $invoice2['sub_total'],
        'total' => $invoice2['total'],
        'tax' => $invoice2['tax'],
        'discount' => $invoice2['discount'],
        'customer_id' => $invoice2['customer_id'],
        'template_name' => $invoice2['template_name'],
        'exchange_rate' => $invoice2['exchange_rate'],
        'base_total' => $invoice2['base_total'],
    ]);

    $this->assertDatabaseHas('invoice_items', [
        'invoice_id' => $invoice2['items'][0]['invoice_id'],
        'item_id' => $invoice2['items'][0]['item_id'],
        'name' => $invoice2['items'][0]['name'],
        'exchange_rate' => $invoice2['items'][0]['exchange_rate'],
        'base_price' => $invoice2['items'][0]['base_price'],
        'base_total' => $invoice2['items'][0]['base_total'],
    ]);

    $this->assertDatabaseHas('taxes', [
        'amount' => $invoice2['taxes'][0]['amount'],
        'name' => $invoice2['taxes'][0]['name'],
        'base_amount' => $invoice2['taxes'][0]['base_amount'],
    ]);
});

test('create invoice omitting currency_id and exchange_rate uses company currency and defaults rate to 1', function () {
    $companyId = User::find(1)->companies()->first()->id;
    $companyCurrency = \App\Models\CompanySetting::getSetting('currency', $companyId);
    $customer = \App\Models\Customer::factory()->create([
        'company_id' => $companyId,
        'currency_id' => $companyCurrency,
    ]);

    $invoice = Invoice::factory()->raw([
        'use_custom_number' => true,
        'customer_id' => $customer->id,
        'discount_type' => 'fixed',
        'discount_val' => 0,
        'sub_total' => 100,
        'total' => 100,
        'tax' => 0,
        'due_amount' => 100,
        'taxes' => [],
        'items' => [InvoiceItem::factory()->raw([
            'price' => 100,
            'quantity' => 1,
            'total' => 100,
        ])],
    ]);
    unset($invoice['currency_id'], $invoice['exchange_rate']);

    postJson('api/v1/invoices', $invoice)->assertCreated();

    $createdInvoice = Invoice::where('customer_id', $customer->id)->latest('id')->first();
    expect($createdInvoice)->not->toBeNull()
        ->and((int) $createdInvoice->currency_id)->toEqual((int) $companyCurrency)
        ->and((float) $createdInvoice->exchange_rate)->toEqual(1.0)
        ->and((float) $createdInvoice->base_total)->toEqual((float) $createdInvoice->total)
        ->and((float) $createdInvoice->base_due_amount)->toEqual((float) $createdInvoice->due_amount);
});

test('update invoice omitting currency_id and exchange_rate uses company currency and defaults rate to 1', function () {
    $companyId = User::find(1)->companies()->first()->id;
    $companyCurrency = \App\Models\CompanySetting::getSetting('currency', $companyId);
    $customer = \App\Models\Customer::factory()->create([
        'company_id' => $companyId,
        'currency_id' => $companyCurrency,
    ]);

    $invoice = Invoice::factory()
        ->hasItems(1)
        ->create([
            'customer_id' => $customer->id,
            'currency_id' => $companyCurrency,
            'exchange_rate' => 1,
            'sub_total' => 100,
            'total' => 100,
            'due_amount' => 100,
            'base_total' => 100,
            'base_due_amount' => 100,
        ]);

    $updateData = Invoice::factory()->raw([
        'customer_id' => $customer->id,
        'sub_total' => 200,
        'total' => 200,
        'due_amount' => 200,
        'items' => [InvoiceItem::factory()->raw([
            'price' => 200,
            'quantity' => 1,
            'total' => 200,
        ])],
    ]);
    unset($updateData['currency_id'], $updateData['exchange_rate']);

    putJson('api/v1/invoices/'.$invoice->id, $updateData)->assertOk();

    $updatedInvoice = Invoice::find($invoice->id);
    expect($updatedInvoice)->not->toBeNull()
        ->and((int) $updatedInvoice->currency_id)->toEqual((int) $companyCurrency)
        ->and((float) $updatedInvoice->exchange_rate)->toEqual(1.0)
        ->and((float) $updatedInvoice->base_total)->toEqual((float) $updatedInvoice->total)
        ->and((float) $updatedInvoice->base_due_amount)->toEqual((float) $updatedInvoice->due_amount);
});

test('show invoice with document-level custom fields loads custom field definition', function () {
    $invoice = Invoice::factory()->create();
    $customField = CustomField::factory()->create([
        'company_id' => $invoice->company_id,
    ]);
    $invoice->fields()->create([
        'custom_field_id' => $customField->id,
        'company_id' => $invoice->company_id,
        'type' => 'string',
        'string_answer' => 'Invoice custom value',
    ]);

    $response = getJson("api/v1/invoices/{$invoice->id}");
    $response->assertOk();
    $fields = $response->json('data.fields');
    expect($fields)->toHaveCount(1);
    expect($fields[0]['custom_field']['id'])->toBe($customField->id);
    expect($fields[0]['company']['id'])->toBe($invoice->company_id);
});

test('preview invoice pdf loads line item taxes under strict mode when tax_per_item is YES', function () {
    $user = User::find(1);
    $company = $user->companies()->first();
    $customer = \App\Models\Customer::factory()->create([
        'company_id' => $company->id,
    ]);
    $taxType = \App\Models\TaxType::factory()->create([
        'company_id' => $company->id,
    ]);

    $invoice = Invoice::factory()->create([
        'company_id' => $company->id,
        'customer_id' => $customer->id,
        'tax_per_item' => 'YES',
    ]);

    $item1 = InvoiceItem::factory()->create([
        'company_id' => $company->id,
        'invoice_id' => $invoice->id,
    ]);
    $item1->taxes()->create([
        'company_id' => $company->id,
        'tax_type_id' => $taxType->id,
        'amount' => 10,
        'percent' => 10,
        'name' => 'VAT',
    ]);

    $item2 = InvoiceItem::factory()->create([
        'company_id' => $company->id,
        'invoice_id' => $invoice->id,
    ]);
    $item2->taxes()->create([
        'company_id' => $company->id,
        'tax_type_id' => $taxType->id,
        'amount' => 20,
        'percent' => 10,
        'name' => 'VAT',
    ]);

    $response = $this->get("/invoices/pdf/{$invoice->unique_hash}?preview=true");
    $response->assertOk();
});

// [cftg-2][1.6] Red before fix: missing/unknown ids 500 (also on invoice create despite
// #115's assert, which skips id-less entries at CreateInvoice.php:218); after the fix all
// three malformed shapes share ONE indistinguishable 422 message (no existence oracle).
test('invoice create malformed custom-field ids share one 422 message', function () {
    $company = \App\Models\User::find(1)->companies()->first();
    $foreign = \App\Models\Company::create([
        'name' => 'CFTG Foreign InvMsg Co', 'owner_id' => \App\Models\User::find(1)->id,
        'slug' => 'cftg-foreign-invmsg', 'unique_hash' => 'cftg-foreign-invmsg-hash',
    ]);
    $foreignField = CustomField::factory()->create(['company_id' => $foreign->id, 'model_type' => 'Invoice', 'type' => 'Input']);

    $base = Invoice::factory()->raw([
        'taxes' => [[...Tax::factory()->raw(), 'DASHBOARD' => true]],
        'items' => [[...InvoiceItem::factory()->raw(), 'index' => 0]],
    ]);

    $messages = [];
    foreach ([
        'no-id' => [['value' => 'x']],
        'unknown' => [['id' => 999999999, 'value' => 'x']],
        'foreign' => [['id' => $foreignField->id, 'value' => 'x']],
    ] as $label => $customFields) {
        $response = $this->postJson('api/v1/invoices', $base + ['customFields' => $customFields]);
        $response->assertUnprocessable();
        $messages[$label] = $response->json('errors.customFields.0');
        expect($messages[$label])->toBeString();
    }

    expect($messages['no-id'])->toBe($messages['unknown'])
        ->and($messages['unknown'])->toBe($messages['foreign'])
        ->and($messages['foreign'])->not->toContain('999999999');
});

// [cftg-5][1.2] Clone of an invoice with own-company fields must keep working after the
// guard lands (internal same-company replay).
test('invoice clone still copies own-company custom fields', function () {
    $company = \App\Models\User::find(1)->companies()->first();
    $ownField = CustomField::factory()->create(['company_id' => $company->id, 'model_type' => 'Invoice', 'type' => 'Input']);
    $invoice = Invoice::factory()->create(['company_id' => $company->id]);
    $invoice->addCustomFields([['id' => $ownField->id, 'value' => 'clone source']]);

    $response = $this->postJson("api/v1/invoices/{$invoice->id}/clone");
    $response->assertSuccessful();

    $clonedId = $response->json('data.id');
    expect($clonedId)->not->toBeNull()
        ->and(\App\Models\CustomFieldValue::where('custom_field_valuable_type', $invoice->getMorphClass())
            ->where('custom_field_valuable_id', $clonedId)
            ->where('custom_field_id', $ownField->id)
            ->exists())->toBeTrue();
});

// [cftg-3][1.2] Invoice update path rejects a foreign id (UpdateInvoice.php:96).
test('invoice updateCustomFields rejects foreign id and still saves own id', function () {
    $company = \App\Models\User::find(1)->companies()->first();
    $foreign = \App\Models\Company::create([
        'name' => 'CFTG Foreign InvUpd Co', 'owner_id' => \App\Models\User::find(1)->id,
        'slug' => 'cftg-foreign-invupd', 'unique_hash' => 'cftg-foreign-invupd-hash',
    ]);
    $foreignField = CustomField::factory()->create(['company_id' => $foreign->id, 'model_type' => 'Invoice', 'type' => 'Input']);
    $ownField = CustomField::factory()->create(['company_id' => $company->id, 'model_type' => 'Invoice', 'type' => 'Input']);
    $invoice = Invoice::factory()->create(['company_id' => $company->id]);

    $thrown = null;

    try {
        $invoice->updateCustomFields([['id' => $foreignField->id, 'value' => 'z']]);
    } catch (\Illuminate\Validation\ValidationException $e) {
        $thrown = $e;
    }

    expect($thrown)->not->toBeNull()
        ->and(\App\Models\CustomFieldValue::where('custom_field_id', $foreignField->id)->exists())->toBeFalse();

    $invoice->updateCustomFields([['id' => $ownField->id, 'value' => 'valid own']]);
    expect(\App\Models\CustomFieldValue::where('custom_field_id', $ownField->id)->exists())->toBeTrue();
});
