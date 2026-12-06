<?php

use App\Http\Controllers\V1\Admin\Expense\ExpensesController;
use App\Http\Requests\ExpenseRequest;
use App\Models\Expense;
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

test('get expenses', function () {
    getJson('api/v1/expenses?page=1')->assertOk();
});

test('create expense', function () {
    $expense = Expense::factory()->raw([
        'amount' => 150,
        'exchange_rate' => 76.217498,
        'base_amount' => 11432.6247,
    ]);

    postJson('api/v1/expenses', $expense)->assertStatus(201);

    $this->assertDatabaseHas('expenses', [
        'notes' => $expense['notes'],
        'expense_category_id' => $expense['expense_category_id'],
        'amount' => $expense['amount'],
        'exchange_rate' => $expense['exchange_rate'],
        'base_amount' => $expense['base_amount'],
    ]);
});

test('store validates using a form request', function () {
    $this->assertActionUsesFormRequest(
        ExpensesController::class,
        'store',
        ExpenseRequest::class
    );
});

test('get expense data', function () {
    $expense = Expense::factory()->create([
        'expense_date' => '2019-02-05',
    ]);

    getJson("api/v1/expenses/{$expense->id}")->assertOk();

    $this->assertDatabaseHas('expenses', [
        'id' => $expense->id,
        'notes' => $expense['notes'],
        'expense_category_id' => $expense['expense_category_id'],
        'amount' => $expense['amount'],
    ]);
});

test('update expense', function () {
    $expense = Expense::factory()->create([
        'expense_date' => '2019-02-05',
    ]);

    $expense2 = Expense::factory()->raw();

    $response = putJson('api/v1/expenses/'.$expense->id, $expense2)->assertOk();

    $this->assertDatabaseHas('expenses', [
        'id' => $expense->id,
        'notes' => $expense2['notes'],
        'expense_category_id' => $expense2['expense_category_id'],
        'amount' => $expense2['amount'],
    ]);

    $this->assertEquals($expense2['notes'], $response->json('data.notes'));
    $this->assertEquals($expense2['amount'], $response->json('data.amount'));
});

test('update validates using a form request', function () {
    $this->assertActionUsesFormRequest(
        ExpensesController::class,
        'update',
        ExpenseRequest::class
    );
});

test('search expenses', function () {
    $filters = [
        'page' => 1,
        'limit' => 15,
        'expense_category_id' => 1,
        'search' => 'cate',
        'from_date' => '2020-07-18',
        'to_date' => '2020-07-20',
    ];

    $queryString = http_build_query($filters, '', '&');

    $response = getJson('api/v1/expenses?'.$queryString);

    $response->assertOk();
});

test('delete multiple expenses', function () {
    $expenses = Expense::factory()->count(3)->create([
        'expense_date' => '2019-02-05',
    ]);

    $data = [
        'ids' => $expenses->pluck('id'),
    ];

    $response = postJson('api/v1/expenses/delete', $data);

    $response
        ->assertOk()
        ->assertJson([
            'success' => true,
        ]);

    foreach ($expenses as $expense) {
        $this->assertModelMissing($expense);
    }
});

test('update expense with EUR currency', function () {
    $expense = Expense::factory()->create([
        'expense_date' => '2019-02-05',
    ]);

    $expense2 = Expense::factory()->raw([
        'amount' => 150,
        'exchange_rate' => 76.217498,
        'base_amount' => 11432.6247,
    ]);

    putJson('api/v1/expenses/'.$expense->id, $expense2)->assertOk();

    $this->assertDatabaseHas('expenses', [
        'id' => $expense->id,
        'expense_category_id' => $expense2['expense_category_id'],
        'amount' => $expense2['amount'],
        'exchange_rate' => $expense2['exchange_rate'],
        'base_amount' => $expense2['base_amount'],
    ]);
});

// [cftg-3][1.5] Red before fix (base bff507c7): expenses currently persist foreign ids.
test('expense create rejects foreign custom-field ids with zero surviving rows', function () {
    $company = \App\Models\User::find(1)->companies()->first();
    $foreign = \App\Models\Company::create([
        'name' => 'CFTG Foreign Exp Co', 'owner_id' => \App\Models\User::find(1)->id,
        'slug' => 'cftg-foreign-exp', 'unique_hash' => 'cftg-foreign-exp-hash',
    ]);
    $foreignField = \App\Models\CustomField::factory()->create(['company_id' => $foreign->id, 'model_type' => 'Expense', 'type' => 'Input']);
    $ownField = \App\Models\CustomField::factory()->create(['company_id' => $company->id, 'model_type' => 'Expense', 'type' => 'Input']);

    $expense = \App\Models\Expense::factory()->raw([
        'company_id' => $company->id, 'amount' => 150, 'exchange_rate' => 1, 'base_amount' => 150,
        'customFields' => [['id' => $ownField->id, 'value' => 'own'], ['id' => $foreignField->id, 'value' => 'foreign']],
    ]);

    $this->postJson('api/v1/expenses', $expense)
        ->assertUnprocessable()
        ->assertJsonValidationErrors('customFields');

    expect(\App\Models\CustomFieldValue::whereIn('custom_field_id', [$ownField->id, $foreignField->id])->exists())->toBeFalse();
});

test('expense updateCustomFields rejects foreign id and still saves own id', function () {
    $company = \App\Models\User::find(1)->companies()->first();
    $foreign = \App\Models\Company::create([
        'name' => 'CFTG Foreign ExpUpd Co', 'owner_id' => \App\Models\User::find(1)->id,
        'slug' => 'cftg-foreign-expupd', 'unique_hash' => 'cftg-foreign-expupd-hash',
    ]);
    $foreignField = \App\Models\CustomField::factory()->create(['company_id' => $foreign->id, 'model_type' => 'Expense', 'type' => 'Input']);
    $ownField = \App\Models\CustomField::factory()->create(['company_id' => $company->id, 'model_type' => 'Expense', 'type' => 'Input']);
    $expense = \App\Models\Expense::factory()->create(['company_id' => $company->id]);

    $thrown = null;

    try {
        $expense->updateCustomFields([['id' => $foreignField->id, 'value' => 'z']]);
    } catch (\Illuminate\Validation\ValidationException $e) {
        $thrown = $e;
    }

    expect($thrown)->not->toBeNull()
        ->and(\App\Models\CustomFieldValue::where('custom_field_id', $foreignField->id)->exists())->toBeFalse();

    $expense->updateCustomFields([['id' => $ownField->id, 'value' => 'valid own']]);
    expect(\App\Models\CustomFieldValue::where('custom_field_id', $ownField->id)->exists())->toBeTrue();
});

test('expense create validates custom fields before storing a receipt', function () {
    \Illuminate\Support\Facades\Storage::fake('public');

    $company = \App\Models\User::find(1)->companies()->first();
    $foreign = \App\Models\Company::create([
        'name' => 'CFTG Foreign ExpReceipt Co', 'owner_id' => \App\Models\User::find(1)->id,
        'slug' => 'cftg-foreign-expreceipt', 'unique_hash' => 'cftg-foreign-expreceipt-hash',
    ]);
    $foreignField = \App\Models\CustomField::factory()->create(['company_id' => $foreign->id, 'model_type' => 'Expense', 'type' => 'Input']);
    $ownField = \App\Models\CustomField::factory()->create(['company_id' => $company->id, 'model_type' => 'Expense', 'type' => 'Input']);
    $payload = \App\Models\Expense::factory()->raw([
        'company_id' => $company->id, 'amount' => 150, 'exchange_rate' => 1, 'base_amount' => 150,
        'customFields' => [['id' => $ownField->id, 'value' => 'own'], ['id' => $foreignField->id, 'value' => 'foreign']],
    ]);
    $thrown = null;

    try {
        app(\App\Actions\Expense\CreateExpense::class)(
            $payload,
            \Illuminate\Http\UploadedFile::fake()->create('receipt.pdf', 100),
            $company->id
        );
    } catch (\Illuminate\Validation\ValidationException $e) {
        $thrown = $e;
    }

    expect($thrown)->not->toBeNull()
        ->and(\App\Models\CustomFieldValue::whereIn('custom_field_id', [$ownField->id, $foreignField->id])->exists())->toBeFalse()
        ->and(\Illuminate\Support\Facades\Storage::disk('public')->allFiles())->toBeEmpty();

    $validPayload = \App\Models\Expense::factory()->raw([
        'company_id' => $company->id, 'amount' => 150, 'exchange_rate' => 1, 'base_amount' => 150,
        'customFields' => [['id' => $ownField->id, 'value' => 'valid own']],
    ]);
    app(\App\Actions\Expense\CreateExpense::class)(
        $validPayload,
        \Illuminate\Http\UploadedFile::fake()->create('valid-receipt.pdf', 100),
        $company->id
    );

    expect(\Illuminate\Support\Facades\Storage::disk('public')->allFiles())->not->toBeEmpty();
});

test('expense update validates custom fields before changing a receipt', function () {
    \Illuminate\Support\Facades\Storage::fake('public');

    $company = \App\Models\User::find(1)->companies()->first();
    $foreign = \App\Models\Company::create([
        'name' => 'CFTG Foreign ExpUpdateReceipt Co', 'owner_id' => \App\Models\User::find(1)->id,
        'slug' => 'cftg-foreign-expupdatereceipt', 'unique_hash' => 'cftg-foreign-expupdatereceipt-hash',
    ]);
    $foreignField = \App\Models\CustomField::factory()->create(['company_id' => $foreign->id, 'model_type' => 'Expense', 'type' => 'Input']);
    $ownField = \App\Models\CustomField::factory()->create(['company_id' => $company->id, 'model_type' => 'Expense', 'type' => 'Input']);
    $expense = \App\Models\Expense::factory()->create(['company_id' => $company->id]);
    $expense->addMedia(\Illuminate\Http\UploadedFile::fake()->create('original-receipt.pdf', 100))->toMediaCollection('receipts');
    $originalMediaUuid = $expense->getFirstMedia('receipts')->uuid;
    $filesBefore = \Illuminate\Support\Facades\Storage::disk('public')->allFiles();
    $thrown = null;

    try {
        app(\App\Actions\Expense\UpdateExpense::class)(
            $expense,
            [
                'notes' => 'rejected update',
                'customFields' => [['id' => $foreignField->id, 'value' => 'foreign']],
            ],
            \Illuminate\Http\UploadedFile::fake()->create('replacement-receipt.pdf', 100),
            true
        );
    } catch (\Illuminate\Validation\ValidationException $e) {
        $thrown = $e;
    }

    $expense = $expense->fresh();
    expect($thrown)->not->toBeNull()
        ->and($expense->getMedia('receipts'))->toHaveCount(1)
        ->and($expense->getFirstMedia('receipts')->uuid)->toBe($originalMediaUuid)
        ->and(\Illuminate\Support\Facades\Storage::disk('public')->allFiles())->toBe($filesBefore);

    app(\App\Actions\Expense\UpdateExpense::class)(
        $expense,
        [
            'notes' => 'valid update',
            'customFields' => [['id' => $ownField->id, 'value' => 'valid own']],
        ],
        \Illuminate\Http\UploadedFile::fake()->create('replacement-receipt.pdf', 100),
        true
    );

    expect($expense->fresh()->getFirstMedia('receipts')->file_name)->toBe('replacement-receipt.pdf');
});
