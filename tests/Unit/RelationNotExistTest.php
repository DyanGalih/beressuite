<?php

use App\Models\Item;
use App\Rules\RelationNotExist;
use Illuminate\Support\Facades\Artisan;

beforeEach(function () {
    Artisan::call('db:seed', ['--class' => 'DatabaseSeeder', '--force' => true]);
    Artisan::call('db:seed', ['--class' => 'DemoSeeder', '--force' => true]);
});

test('missing relation record fails validation instead of erroring', function () {
    $rule = new RelationNotExist(Item::class, 'invoiceItems');

    expect($rule->passes('ids', 999999))->toBeFalse();
});

test('existing record without the relation passes validation', function () {
    $item = Item::factory()->create();
    $rule = new RelationNotExist(Item::class, 'invoiceItems');

    expect($rule->passes('ids', $item->id))->toBeTrue();
});
