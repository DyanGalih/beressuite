<?php

use App\Models\Company;
use App\Models\CompanySetting;
use App\Models\Customer;
use App\Models\RecurringInvoice;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    Artisan::call('db:seed', ['--class' => 'DatabaseSeeder', '--force' => true]);
    Artisan::call('db:seed', ['--class' => 'DemoSeeder', '--force' => true]);
});

test('tenant foreign keys are configured to cascade or null on delete', function () {
    $companyTables = [
        'company_settings',
        'tax_types',
        'custom_field_values',
        'transactions',
        'customers',
        'taxes',
        'recurring_invoices',
        'exchange_rate_logs',
        'custom_fields',
        'exchange_rate_providers',
    ];

    foreach ($companyTables as $tableName) {
        $foreignKeys = collect(DB::select("PRAGMA foreign_key_list('{$tableName}')"));
        $companyKey = $foreignKeys->first(fn ($key) => $key->from === 'company_id');

        expect($companyKey)->not->toBeNull("Missing company_id foreign key on {$tableName}")
            ->and($companyKey->table)->toBe('companies')
            ->and(strtoupper($companyKey->on_delete))->toBe('CASCADE');
    }

    $expenseKeys = collect(DB::select("PRAGMA foreign_key_list('expenses')"));
    $customerKey = $expenseKeys->first(fn ($key) => $key->from === 'customer_id');

    expect($customerKey)->not->toBeNull('Missing customer_id foreign key on expenses')
        ->and($customerKey->table)->toBe('customers')
        ->and(strtoupper($customerKey->on_delete))->toBe('SET NULL');
});

test('deleting a company removes its settings, customers, and recurring invoices', function () {
    DB::statement('PRAGMA foreign_keys = ON');
    $enforced = (int) DB::selectOne('PRAGMA foreign_keys')->foreign_keys;

    if ($enforced !== 1) {
        $this->markTestSkipped('SQLite foreign keys cannot be enabled inside the test transaction.');
    }

    $company = Company::create(['name' => 'Cascade Probe Company']);
    CompanySetting::setSettings(['cascade_probe' => 'yes'], $company->id);
    $customer = Customer::factory()->create(['company_id' => $company->id]);
    $recurring = RecurringInvoice::factory()->create([
        'company_id' => $company->id,
        'customer_id' => $customer->id,
    ]);

    $company->delete();

    expect(Company::find($company->id))->toBeNull()
        ->and(Customer::find($customer->id))->toBeNull()
        ->and(RecurringInvoice::find($recurring->id))->toBeNull();
});
