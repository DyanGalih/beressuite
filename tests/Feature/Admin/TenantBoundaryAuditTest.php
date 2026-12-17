<?php

use App\Actions\Customer\DeleteCustomers;
use App\Actions\Estimate\DeleteEstimates;
use App\Actions\Expense\DeleteExpenses;
use App\Actions\Item\DeleteItems;
use App\Models\Company;
use App\Models\Customer;
use App\Models\Estimate;
use App\Models\Expense;
use App\Models\Item;
use App\Models\PersonalAccessToken;
use App\Models\User;
use App\Policies\RolePolicy;
use App\Policies\SettingsPolicy;
use Illuminate\Support\Facades\Artisan;

beforeEach(function () {
    Artisan::call('db:seed', ['--class' => 'DatabaseSeeder', '--force' => true]);
    Artisan::call('db:seed', ['--class' => 'DemoSeeder', '--force' => true]);

    $this->user = User::find(1);
    $this->company = $this->user->companies()->first();
});

test('delete actions never remove rows owned by another company', function () {
    $other = Company::create(['name' => 'Other Tenant Co']);
    $estimate = Estimate::factory()->create(['company_id' => $other->id]);
    $item = Item::factory()->create(['company_id' => $other->id]);
    $expense = Expense::factory()->create(['company_id' => $other->id]);
    $customer = Customer::factory()->create(['company_id' => $other->id]);

    (new DeleteEstimates())([$estimate->id], $this->company->id);
    (new DeleteItems())([$item->id], $this->company->id);
    (new DeleteExpenses())([$expense->id], $this->company->id);
    (new DeleteCustomers())([$customer->id], $this->company->id);

    expect(Estimate::find($estimate->id))->not->toBeNull()
        ->and(Item::find($item->id))->not->toBeNull()
        ->and(Expense::find($expense->id))->not->toBeNull()
        ->and(Customer::find($customer->id))->not->toBeNull();
});

test('document DTOs do not read company id from request input', function () {
    foreach ([
        app_path('Data/Invoice/InvoiceData.php'),
        app_path('Data/Estimate/EstimateData.php'),
        app_path('Data/Payment/PaymentData.php'),
        app_path('Data/Expense/ExpenseData.php'),
    ] as $path) {
        $contents = file_get_contents($path);

        expect($contents)->not->toContain("input('company_id')")
            ->not->toContain('$request->company_id');
    }
});

test('a company-pinned token cannot reach another company settings or roles', function () {
    $other = Company::create(['name' => 'Pinned Token Other Co']);
    $other->owner_id = $this->user->id;
    $other->save();
    $this->user->companies()->attach($other->id);
    $this->user->unsetRelation('companies');

    $token = PersonalAccessToken::forceCreate([
        'name' => 'pinned',
        'tokenable_type' => User::class,
        'tokenable_id' => $this->user->id,
        'token' => hash('sha256', 'pinned-test-token'),
        'abilities' => ['*'],
        'company_id' => $this->company->id,
    ]);
    $this->user->withAccessToken($token);

    request()->headers->set('company', $other->id);
    expect((new SettingsPolicy())->manageSettings($this->user))->toBeFalse()
        ->and((new RolePolicy())->viewAny($this->user))->toBeFalse();

    request()->headers->set('company', $this->company->id);
    expect((new SettingsPolicy())->manageSettings($this->user))->toBeTrue()
        ->and((new RolePolicy())->viewAny($this->user))->toBeTrue();
});

test('scoped expense deletion still runs custom-field cleanup', function () {
    $category = \App\Models\ExpenseCategory::factory()->create(['company_id' => $this->company->id]);
    $expense = Expense::factory()->create([
        'company_id' => $this->company->id,
        'expense_category_id' => $category->id,
    ]);
    $field = \App\Models\CustomField::factory()->create([
        'company_id' => $this->company->id,
        'model_type' => 'Expense',
        'type' => 'Text',
        'name' => 'Expense Note',
    ]);
    $value = \App\Models\CustomFieldValue::create([
        'custom_field_valuable_type' => $expense->getMorphClass(),
        'custom_field_valuable_id' => $expense->id,
        'type' => 'Text',
        'custom_field_id' => $field->id,
        'company_id' => $field->company_id,
        'string_answer' => 'poisoned',
    ]);

    (new DeleteExpenses())([$expense->id], $this->company->id);

    expect(Expense::find($expense->id))->toBeNull()
        ->and(\App\Models\CustomFieldValue::find($value->id))->toBeNull();
});
