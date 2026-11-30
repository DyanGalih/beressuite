<?php

namespace Tests\Feature\Customer;

use App\Models\Customer;
use App\Models\Expense;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;
use Laravel\Sanctum\Sanctum;

use function Pest\Laravel\getJson;

beforeEach(function () {
    Artisan::call('db:seed', ['--class' => 'DatabaseSeeder', '--force' => true]);
    Artisan::call('db:seed', ['--class' => 'DemoSeeder', '--force' => true]);

    $customer = Customer::factory()->create();

    Sanctum::actingAs(
        $customer,
        ['*'],
        'customer'
    );
});

test('get customer expenses', function () {
    $customer = Auth::guard('customer')->user();

    getJson("api/v1/{$customer->company->slug}/customer/expenses?page=1")->assertOk();
});

test('get customer expense', function () {
    $customer = Auth::guard('customer')->user();
    $category = \App\Models\ExpenseCategory::factory()->create(['company_id' => $customer->company->id]);

    $expense = Expense::factory()->create([
        'customer_id' => $customer->id,
        'company_id' => $customer->company->id,
        'expense_category_id' => $category->id,
    ]);

    $response = getJson("/api/v1/{$customer->company->slug}/customer/expenses/{$expense->id}")
        ->assertOk();

    expect($response->json('data.expense_category'))->not->toBeNull();
    expect($response->json('data.company'))->not->toBeNull();
    expect($response->json('data.currency'))->not->toBeNull();
});

test('get customer expenses with multiple distinct categories loads without lazy loading violations under strict mode', function () {
    $customer = Auth::guard('customer')->user();
    $cat1 = \App\Models\ExpenseCategory::factory()->create(['company_id' => $customer->company->id]);
    $cat2 = \App\Models\ExpenseCategory::factory()->create(['company_id' => $customer->company->id]);

    $paymentMethod = \App\Models\PaymentMethod::factory()->create(['company_id' => $customer->company->id]);

    Expense::factory()->create([
        'customer_id' => $customer->id,
        'company_id' => $customer->company->id,
        'expense_category_id' => $cat1->id,
        'payment_method_id' => $paymentMethod->id,
    ]);
    Expense::factory()->create([
        'customer_id' => $customer->id,
        'company_id' => $customer->company->id,
        'expense_category_id' => $cat2->id,
    ]);

    $response = getJson("api/v1/{$customer->company->slug}/customer/expenses?page=1");
    $response->assertOk()
        ->assertJsonCount(2, 'data');
    expect($response->json('data.0.customer'))->not->toBeNull();
    expect($response->json('data.0.payment_method'))->not->toBeNull();
});
