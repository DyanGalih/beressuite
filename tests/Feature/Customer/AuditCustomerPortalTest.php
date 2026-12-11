<?php

use App\Models\Company;
use App\Models\Customer;
use App\Models\Expense;
use App\Models\ExpenseCategory;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;
use Laravel\Sanctum\Sanctum;

use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;

beforeEach(function () {
    Artisan::call('db:seed', ['--class' => 'DatabaseSeeder', '--force' => true]);
    Artisan::call('db:seed', ['--class' => 'DemoSeeder', '--force' => true]);

    $customer = Customer::factory()->create();
    Sanctum::actingAs($customer, ['*'], 'customer');
});

test('customer expense total count is scoped to the authenticated customer', function () {
    $customer = Auth::guard('customer')->user();
    $category = ExpenseCategory::factory()->create(['company_id' => $customer->company_id]);

    Expense::factory()->create([
        'company_id' => $customer->company_id,
        'customer_id' => $customer->id,
        'expense_category_id' => $category->id,
    ]);

    $otherCompany = Company::create(['name' => 'Other Company']);
    $otherCustomer = Customer::factory()->create([
        'company_id' => $otherCompany->id,
    ]);
    Expense::factory()->create([
        'company_id' => $otherCompany->id,
        'customer_id' => $otherCustomer->id,
    ]);

    getJson("api/v1/{$customer->company->slug}/customer/expenses?page=1")
        ->assertOk()
        ->assertJsonPath('meta.expenseTotalCount', 1);
});

test('updating only billing leaves the shipping address intact', function () {
    $customer = Auth::guard('customer')->user();
    $customer->addresses()->create([
        'name' => 'Original Shipping',
        'type' => 'shipping',
    ]);
    $originalShipping = $customer->shippingAddress()->first();

    postJson("api/v1/{$customer->company->slug}/customer/profile", [
        'billing' => [
            'name' => 'Updated Billing',
            'address_street_1' => 'Billing Street',
        ],
    ])->assertOk();

    $customer->refresh();

    expect($customer->billingAddress()->first()?->name)->toEqual('Updated Billing')
        ->and($customer->shippingAddress()->first()?->id)->toEqual($originalShipping->id)
        ->and($customer->shippingAddress()->first()?->name)->toEqual('Original Shipping');
});

test('profile email uniqueness is scoped and spoofed company id is ignored', function () {
    $customer = Auth::guard('customer')->user();

    postJson("api/v1/{$customer->company->slug}/customer/profile", [
        'email' => $customer->email,
    ])->assertOk();

    $otherCompany = Company::create(['name' => 'Another Company']);
    Customer::factory()->create([
        'company_id' => $otherCompany->id,
        'email' => $customer->email,
    ]);

    postJson("api/v1/{$customer->company->slug}/customer/profile", [
        'shipping' => [
            'name' => 'Spoofed',
            'address_street_1' => 'Street',
            'company_id' => $otherCompany->id,
        ],
    ])->assertOk();

    $shipping = $customer->fresh()->shippingAddress()->first();

    expect((int) $shipping->company_id)->toEqual((int) $customer->company_id)
        ->and($shipping->name)->toEqual('Spoofed');
});
