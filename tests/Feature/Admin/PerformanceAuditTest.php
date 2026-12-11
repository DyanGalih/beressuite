<?php

use App\Models\Customer;
use App\Models\Expense;
use App\Models\ExpenseCategory;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\User;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;

use function Pest\Laravel\getJson;
use function Pest\Laravel\putJson;

beforeEach(function () {
    Artisan::call('db:seed', ['--class' => 'DatabaseSeeder', '--force' => true]);
    Artisan::call('db:seed', ['--class' => 'DemoSeeder', '--force' => true]);

    $user = User::find(1);
    $this->company = $user->companies()->first();
    $this->withHeaders(['company' => $this->company->id]);
    Sanctum::actingAs($user, ['*']);
});

test('customer stats uses a bounded number of aggregate queries', function () {
    $customer = Customer::factory()->create(['company_id' => $this->company->id]);

    Invoice::factory()->count(3)->create([
        'company_id' => $this->company->id,
        'customer_id' => $customer->id,
        'invoice_date' => now()->startOfMonth(),
    ]);
    Payment::factory()->count(3)->create([
        'company_id' => $this->company->id,
        'customer_id' => $customer->id,
        'payment_date' => now()->startOfMonth(),
    ]);
    Expense::factory()->count(3)->create([
        'company_id' => $this->company->id,
        'customer_id' => $customer->id,
        'expense_date' => now()->startOfMonth(),
    ]);

    DB::flushQueryLog();
    DB::enableQueryLog();
    getJson("api/v1/customers/{$customer->id}/stats")->assertOk();
    $queries = DB::getQueryLog();
    DB::disableQueryLog();

    $aggregateQueries = collect($queries)->filter(
        fn (array $query): bool => preg_match('/sum\(|group by/i', $query['query']) === 1
    );

    expect($aggregateQueries)->toHaveCount(3);
});

test('category listing loads amounts without per-row queries', function () {
    $makeCategories = function (int $count, int $offset): void {
        foreach (range(1, $count) as $index) {
            $category = ExpenseCategory::factory()->create([
                'company_id' => $this->company->id,
                'name' => 'Category '.($offset + $index),
            ]);
            Expense::factory()->create([
                'company_id' => $this->company->id,
                'expense_category_id' => $category->id,
            ]);
        }
    };

    $makeCategories(4, 0);
    getJson('api/v1/categories?limit=100')->assertOk(); // warm settings/serialization caches

    DB::flushQueryLog();
    DB::enableQueryLog();
    getJson('api/v1/categories?limit=100')->assertOk();
    $withFour = count(DB::getQueryLog());

    $makeCategories(8, 4);

    DB::flushQueryLog();
    getJson('api/v1/categories?limit=100')->assertOk();
    $withTwelve = count(DB::getQueryLog());
    DB::disableQueryLog();

    expect($withTwelve)->toBe($withFour);
});

test('tenant composite indexes exist and standalone export indexes are gone', function () {
    $expectations = [
        'company_settings' => ['company_id', 'option'],
        'invoices' => ['company_id', 'customer_id'],
        'invoice_exports' => ['company_id', 'status'],
        'payments' => ['company_id', 'customer_id'],
        'expenses' => ['company_id', 'expense_date'],
        'taxes' => ['company_id', 'currency_id'],
    ];

    foreach ($expectations as $tableName => $columns) {
        $indexes = Schema::getIndexes($tableName);
        $match = collect($indexes)->first(fn (array $index): bool => $index['columns'] === $columns);

        expect($match)->not->toBeNull("{$tableName} must have a (".implode(', ', $columns).') index');
    }

    $exportIndexes = array_column(Schema::getIndexes('invoice_exports'), 'name');

    expect($exportIndexes)->toContain('invoice_exports_user_id_index')
        ->toContain('invoice_exports_file_disk_id_index')
        ->not->toContain('invoice_exports_status_index');
});

test('customer stats uses the unescaped MySQL month format', function () {
    $source = file_get_contents(app_path('Http/Controllers/V1/Admin/Customer/CustomerStatsController.php'));

    expect($source)
        ->toContain("DATE_FORMAT(%s, '%Y-%m')")
        ->toContain("to_char(%s, 'YYYY-MM')")
        ->not->toContain('%%Y');
});

test('updated category response keeps its expense total', function () {
    $category = ExpenseCategory::factory()->create([
        'company_id' => $this->company->id,
        'name' => 'Updated Category',
    ]);
    Expense::factory()->count(2)->create([
        'company_id' => $this->company->id,
        'expense_category_id' => $category->id,
        'amount' => 50,
    ]);

    $response = putJson("api/v1/categories/{$category->id}", [
        'name' => 'Renamed Category',
    ])->assertOk();

    expect((float) $response->json('data.amount'))->toBe(100.0);
});

test('user detail keeps company roles for the role selector', function () {
    $user = User::find(1);
    $response = getJson("api/v1/users/{$user->id}")->assertOk();
    $companies = $response->json('data.companies');

    expect($companies)->not->toBeEmpty()
        ->and($companies[0]['roles'])->not->toBeEmpty();
});

test('nested expense category keeps its total', function () {
    $category = ExpenseCategory::factory()->create([
        'company_id' => $this->company->id,
        'name' => 'Nested Category',
    ]);
    Expense::factory()->count(2)->create([
        'company_id' => $this->company->id,
        'expense_category_id' => $category->id,
        'amount' => 25,
    ]);

    $expense = Expense::where('expense_category_id', $category->id)->first();
    $response = getJson("api/v1/expenses/{$expense->id}")->assertOk();

    expect((float) $response->json('data.expense_category.amount'))->toBe(50.0);
});

test('composite index rollback restores a company_id-leading index', function () {
    $source = file_get_contents(database_path('migrations/2026_12_11_000001_add_tenant_composite_indexes.php'));

    expect($source)
        ->toContain('hasRemainingCompanyIndex')
        ->toContain('_company_id_index');
});
