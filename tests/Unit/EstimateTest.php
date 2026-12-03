<?php

use App\Actions\Estimate\CreateEstimate;
use App\Actions\Estimate\UpdateEstimate;
use App\Models\Estimate;
use App\Models\EstimateItem;
use App\Models\Tax;
use Illuminate\Support\Facades\Artisan;

beforeEach(function () {
    Artisan::call('db:seed', ['--class' => 'DatabaseSeeder', '--force' => true]);
    Artisan::call('db:seed', ['--class' => 'DemoSeeder', '--force' => true]);
});

test('estimate has many estimate items', function () {
    $estimate = Estimate::factory()->create();

    $estimate = Estimate::factory()->hasItems(5)->create();

    $this->assertCount(5, $estimate->items);

    $this->assertTrue($estimate->items()->exists());
});

test('estimate belongs to customer', function () {
    $estimate = Estimate::factory()->forCustomer()->create();

    $this->assertTrue($estimate->customer()->exists());
});

test('estimate has many taxes', function () {
    $estimate = Estimate::factory()->hasTaxes(5)->create();

    $this->assertCount(5, $estimate->taxes);

    $this->assertTrue($estimate->taxes()->exists());
});

test('create estimate', function () {
    $estimate = Estimate::factory()->raw([
        'use_custom_number' => true,
        'estimate_number' => 'UNIT-EST-000001',
    ]);

    $item = EstimateItem::factory()->raw();

    $estimate['items'] = [];
    array_push($estimate['items'], $item);

    $estimate['taxes'] = [];
    array_push($estimate['taxes'], Tax::factory()->raw());

    $response = app(CreateEstimate::class)($estimate, $estimate['items'], $estimate['taxes']);

    $this->assertDatabaseHas('estimate_items', [
        'estimate_id' => $response->id,
        'name' => $item['name'],
        'description' => $item['description'],
        'price' => $item['price'],
        'quantity' => $item['quantity'],
        'total' => $item['total'],
    ]);

    $this->assertDatabaseHas('estimates', [
        'estimate_number' => $estimate['estimate_number'],
        'customer_id' => $estimate['customer_id'],
        'template_name' => $estimate['template_name'],
        'discount_type' => $estimate['discount_type'],
        'notes' => $estimate['notes'],
    ]);
});

test('update estimate', function () {
    $estimate = Estimate::factory()->hasItems()->hasTaxes()->create();

    $newEstimate = Estimate::factory()->raw();

    $item = EstimateItem::factory()->raw([
        'estimate_id' => $estimate->id,
    ]);

    $newEstimate['items'] = [];
    $newEstimate['taxes'] = [];

    array_push($newEstimate['items'], $item);
    array_push($newEstimate['taxes'], Tax::factory()->raw());

    $estimate_number = explode("-", $newEstimate['estimate_number']);

    $number_attributes['estimate_number'] = $estimate_number[0].'-'.sprintf('%06d', intval($estimate_number[1]));

    app(UpdateEstimate::class)($estimate, $newEstimate, $newEstimate['items'], $newEstimate['taxes']);

    $this->assertDatabaseHas('estimate_items', [
        'estimate_id' => $estimate->id,
        'name' => $item['name'],
        'description' => $item['description'],
        'price' => $item['price'],
        'total' => $item['total'],
        'quantity' => $item['quantity'],
    ]);

    $this->assertDatabaseHas('estimates', [
        'estimate_number' => $newEstimate['estimate_number'],
        'customer_id' => $newEstimate['customer_id'],
        'template_name' => $newEstimate['template_name'],
        'discount_type' => $newEstimate['discount_type'],
        'notes' => $newEstimate['notes'],
    ]);
});

test('create items', function () {
    $estimate = Estimate::factory()->create();

    $items = [];

    $item = EstimateItem::factory()->raw([
        'estimate_id' => $estimate->id,
        'title' => 'Display title',
        'totalTax' => 10,
        'taxes' => [
            Tax::factory()->raw([
                'type' => 'GENERAL',
                'tax_type' => 'VAT',
                'currency' => 'USD',
                'collective_tax' => false,
            ]),
        ],
    ]);

    array_push($items, $item);

    CreateEstimate::createItems($estimate, $items, $estimate->exchange_rate);

    $this->assertDatabaseHas('estimate_items', [
        'estimate_id' => $estimate->id,
        'description' => $item['description'],
        'price' => $item['price'],
        'tax' => $item['tax'],
        'quantity' => $item['quantity'],
        'total' => $item['total'],
    ]);

    $this->assertCount(1, $estimate->items);
});

test('create taxes', function () {
    $estimate = Estimate::factory()->create();
    $taxes = [];

    $tax1 = Tax::factory()->raw([
        'estimate_id' => $estimate->id,
        'type' => 'GENERAL',
        'tax_type' => 'VAT',
        'currency' => 'USD',
        'collective_tax' => false,
    ]);

    $tax2 = Tax::factory()->raw([
        'estimate_id' => $estimate->id,
        'type' => 'GENERAL',
        'tax_type' => 'VAT',
        'currency' => 'USD',
        'collective_tax' => false,
    ]);

    array_push($taxes, $tax1);
    array_push($taxes, $tax2);

    CreateEstimate::createTaxes($estimate, $taxes, $estimate->exchange_rate);

    $this->assertCount(2, $estimate->taxes);

    $this->assertDatabaseHas('taxes', [
        'estimate_id' => $estimate->id,
        'name' => $tax1['name'],
        'amount' => $tax1['amount'],
    ]);
});
