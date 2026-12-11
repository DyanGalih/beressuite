<?php

use App\Models\Customer;
use App\Models\Invoice;
use Illuminate\Support\Facades\Artisan;

beforeEach(function () {
    Artisan::call('db:seed', ['--class' => 'DatabaseSeeder', '--force' => true]);
    Artisan::call('db:seed', ['--class' => 'DemoSeeder', '--force' => true]);
});

test('sequence migration assigns per-customer sequential numbers', function () {
    $customer = Customer::factory()->create();

    $first = Invoice::factory()->create([
        'company_id' => $customer->company_id,
        'customer_id' => $customer->id,
        'invoice_number' => 'INV-000001',
        'sequence_number' => null,
        'customer_sequence_number' => null,
    ]);
    $second = Invoice::factory()->create([
        'company_id' => $customer->company_id,
        'customer_id' => $customer->id,
        'invoice_number' => 'INV-000002',
        'sequence_number' => null,
        'customer_sequence_number' => null,
    ]);

    if (! class_exists('AddSequenceColumn')) {
        require_once database_path('migrations/2021_09_28_130822_add_sequence_column.php');
    }

    (new AddSequenceColumn())->up();

    expect((int) $first->fresh()->customer_sequence_number)->toBe(1)
        ->and((int) $second->fresh()->customer_sequence_number)->toBe(2);
});
