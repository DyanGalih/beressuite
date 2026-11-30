<?php

use App\Models\CompanySetting;
use App\Models\Currency;
use App\Models\Customer;
use App\Models\Estimate;
use App\Models\EstimateItem;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\Tax;
use App\Models\TaxType;
use App\Models\User;
use Illuminate\Support\Facades\Artisan;
use Laravel\Sanctum\Sanctum;

use function Pest\Laravel\postJson;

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

test('bulk update exchange rate updates invoices and estimates with items and taxes under strict mode', function () {
    $user = User::find(1);
    $company = $user->companies()->first();
    CompanySetting::setSettings(['bulk_exchange_rate_configured' => 'NO'], $company->id);

    $currency = Currency::first();
    $customer = Customer::factory()->create([
        'company_id' => $company->id,
        'currency_id' => $currency->id,
    ]);
    $taxType = TaxType::factory()->create(['company_id' => $company->id]);

    $invoice1 = Invoice::factory()->create([
        'company_id' => $company->id,
        'customer_id' => $customer->id,
        'currency_id' => $currency->id,
        'sub_total' => 100,
        'total' => 110,
        'due_amount' => 110,
        'tax' => 10,
    ]);
    $item1 = InvoiceItem::factory()->create([
        'company_id' => $company->id,
        'invoice_id' => $invoice1->id,
        'price' => 100,
        'total' => 100,
        'tax' => 10,
    ]);
    $item1->taxes()->create([
        'company_id' => $company->id,
        'tax_type_id' => $taxType->id,
        'amount' => 10,
        'percent' => 10,
        'name' => 'VAT',
    ]);

    $invoice2 = Invoice::factory()->create([
        'company_id' => $company->id,
        'customer_id' => $customer->id,
        'currency_id' => $currency->id,
        'sub_total' => 200,
        'total' => 220,
        'due_amount' => 220,
        'tax' => 20,
    ]);
    $item2 = InvoiceItem::factory()->create([
        'company_id' => $company->id,
        'invoice_id' => $invoice2->id,
        'price' => 200,
        'total' => 200,
        'tax' => 20,
    ]);
    $item2->taxes()->create([
        'company_id' => $company->id,
        'tax_type_id' => $taxType->id,
        'amount' => 20,
        'percent' => 10,
        'name' => 'VAT',
    ]);

    $estimate = Estimate::factory()->create([
        'company_id' => $company->id,
        'customer_id' => $customer->id,
        'currency_id' => $currency->id,
        'sub_total' => 50,
        'total' => 55,
        'tax' => 5,
    ]);
    $estItem = EstimateItem::factory()->create([
        'company_id' => $company->id,
        'estimate_id' => $estimate->id,
        'price' => 50,
        'total' => 50,
        'tax' => 5,
    ]);
    $estItem->taxes()->create([
        'company_id' => $company->id,
        'tax_type_id' => $taxType->id,
        'amount' => 5,
        'percent' => 10,
        'name' => 'VAT',
    ]);

    $response = postJson('/api/v1/currencies/bulk-update-exchange-rate', [
        'currencies' => [
            [
                'id' => $currency->id,
                'exchange_rate' => 1.5,
            ],
        ],
    ]);

    $response->assertOk();
    $response->assertJson(['success' => true]);

    $invoice1->refresh();
    expect((float) $invoice1->exchange_rate)->toEqual(1.5)
        ->and((float) $invoice1->base_total)->toEqual(165.0);
    $item1->refresh();
    expect((float) $item1->exchange_rate)->toEqual(1.5)
        ->and((float) $item1->base_price)->toEqual(150.0);
    $itemTax = Tax::where('invoice_item_id', $item1->id)->first();
    expect((float) $itemTax->exchange_rate)->toEqual(1.5)
        ->and((float) $itemTax->base_amount)->toEqual(15.0);

    expect(CompanySetting::getSetting('bulk_exchange_rate_configured', $company->id))->toBe('YES');
});
