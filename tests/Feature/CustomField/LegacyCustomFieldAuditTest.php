<?php

use App\Models\Company;
use App\Models\Customer;
use App\Models\CustomField;
use App\Models\CustomFieldValue;
use App\Models\Estimate;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use Illuminate\Support\Facades\Artisan;
use Laravel\Sanctum\Sanctum;

beforeEach(function () {
    Artisan::call('db:seed', ['--class' => 'DatabaseSeeder', '--force' => true]);
    Artisan::call('db:seed', ['--class' => 'DemoSeeder', '--force' => true]);

    $user = \App\Models\User::find(1);
    $this->company = $user->companies()->first();
    $this->withHeaders(['company' => $this->company->id]);
    Sanctum::actingAs($user, ['*']);
});

function poisonedFixture(object $test): array
{
    $otherCompany = Company::create(['name' => 'Legacy Other Company']);
    $customer = Customer::factory()->create(['company_id' => $otherCompany->id]);
    $invoice = Invoice::factory()->create([
        'company_id' => $otherCompany->id,
        'customer_id' => $customer->id,
    ]);

    $foreignField = CustomField::factory()->create([
        'company_id' => $test->company->id,
        'model_type' => 'Invoice',
        'type' => 'Text',
        'name' => 'PO Number',
        'label' => 'PO Number',
    ]);
    $cleanField = CustomField::factory()->create([
        'company_id' => $otherCompany->id,
        'model_type' => 'Invoice',
        'type' => 'Text',
        'name' => 'Reference',
        'label' => 'Reference',
    ]);

    $poisoned = CustomFieldValue::create([
        'custom_field_valuable_type' => $invoice->getMorphClass(),
        'custom_field_valuable_id' => $invoice->id,
        'type' => 'Text',
        'custom_field_id' => $foreignField->id,
        'company_id' => $foreignField->company_id,
        'string_answer' => 'legacy value',
    ]);
    $clean = CustomFieldValue::create([
        'custom_field_valuable_type' => $invoice->getMorphClass(),
        'custom_field_valuable_id' => $invoice->id,
        'type' => 'Text',
        'custom_field_id' => $cleanField->id,
        'company_id' => $cleanField->company_id,
        'string_answer' => 'clean value',
    ]);

    return [$otherCompany, $invoice, $foreignField, $cleanField, $poisoned, $clean];
}

test('audit reports only poisoned values and makes no changes', function () {
    [, , , , $poisoned, $clean] = poisonedFixture($this);

    Artisan::call('custom-fields:audit-legacy');
    $output = Artisan::output();

    expect($output)->toContain((string) $poisoned->id)
        ->toContain('1 poisoned row')
        ->not->toContain('Value '.$clean->id)
        ->and(CustomFieldValue::find($poisoned->id))->not->toBeNull();
});

test('repair remaps a poisoned row to the owning company field and unblocks the guard', function () {
    [$otherCompany, $invoice, , , $poisoned] = poisonedFixture($this);
    $replacement = CustomField::factory()->create([
        'company_id' => $otherCompany->id,
        'model_type' => 'Invoice',
        'type' => 'Text',
        'name' => 'PO Number',
        'label' => 'PO Number',
    ]);

    Artisan::call('custom-fields:audit-legacy', ['--repair' => true, '--force' => true]);

    $poisoned->refresh();

    expect((int) $poisoned->custom_field_id)->toBe((int) $replacement->id)
        ->and((int) $poisoned->company_id)->toBe((int) $otherCompany->id)
        ->and(CustomField::whereCompany($otherCompany->id)->find($poisoned->custom_field_id))->not->toBeNull();

    $invoice->addCustomFields([['id' => $poisoned->custom_field_id, 'value' => 'replayed']]);

    expect($invoice->fresh()->fields()->where('custom_field_id', $replacement->id)->exists())->toBeTrue();
});

test('repair does not remap to a same-named field of another model or type', function () {
    [$otherCompany, , $foreignField, , $poisoned] = poisonedFixture($this);
    CustomField::factory()->create([
        'company_id' => $otherCompany->id,
        'model_type' => 'Customer',
        'type' => 'Text',
        'name' => 'PO Number',
        'label' => 'PO Number',
    ]);

    Artisan::call('custom-fields:audit-legacy', ['--repair' => true, '--force' => true]);

    expect(CustomFieldValue::find($poisoned->id))->toBeNull();
});

test('repair leaves an ambiguous row untouched when several fields are compatible', function () {
    [$otherCompany, , $foreignField, , $poisoned] = poisonedFixture($this);
    $originalFieldId = (int) $foreignField->id;
    foreach ([1, 2] as $index) {
        CustomField::factory()->create([
            'company_id' => $otherCompany->id,
            'model_type' => 'Invoice',
            'type' => 'Text',
            'name' => 'PO Number',
            'label' => 'PO Number '.$index,
        ]);
    }

    Artisan::call('custom-fields:audit-legacy', ['--repair' => true, '--force' => true]);
    $output = Artisan::output();
    $poisoned->refresh();

    expect((int) $poisoned->custom_field_id)->toBe($originalFieldId)
        ->and(CustomFieldValue::find($poisoned->id))->not->toBeNull()
        ->and($output)->toContain('left 1 ambiguous');
});

test('repair leaves a conflicting destination row untouched', function () {
    [$otherCompany, $invoice, $foreignField, , $poisoned] = poisonedFixture($this);
    $replacement = CustomField::factory()->create([
        'company_id' => $otherCompany->id,
        'model_type' => 'Invoice',
        'type' => 'Text',
        'name' => 'PO Number',
        'label' => 'PO Number',
    ]);
    CustomFieldValue::create([
        'custom_field_valuable_type' => $invoice->getMorphClass(),
        'custom_field_valuable_id' => $invoice->id,
        'type' => 'Text',
        'custom_field_id' => $replacement->id,
        'company_id' => $otherCompany->id,
        'string_answer' => 'existing destination',
    ]);

    Artisan::call('custom-fields:audit-legacy', ['--repair' => true, '--force' => true]);
    $output = Artisan::output();

    expect((int) $poisoned->fresh()->custom_field_id)->toBe((int) $foreignField->id)
        ->and($output)->toContain('1 conflicting');
});

test('cleanup flushes the owning entity detail cache', function () {
    [, $invoice, , , $poisoned] = poisonedFixture($this);
    $key = \App\Models\Invoice::detailCacheKey('admin', $invoice->company_id, $invoice->id);
    \Illuminate\Support\Facades\Cache::put($key, ['stale' => true], 900);

    Artisan::call('custom-fields:audit-legacy', ['--delete' => true, '--force' => true]);

    expect(\Illuminate\Support\Facades\Cache::get($key))->toBeNull()
        ->and(CustomFieldValue::find($poisoned->id))->toBeNull();
});

test('cleanup handles owners with different cache APIs', function () {
    $otherCompany = Company::create(['name' => 'Cache API Company']);
    $customer = Customer::factory()->create(['company_id' => $otherCompany->id]);
    $estimate = Estimate::factory()->create(['company_id' => $otherCompany->id]);

    $customerField = CustomField::factory()->create([
        'company_id' => $this->company->id,
        'model_type' => 'Customer',
        'type' => 'Text',
        'name' => 'Owner Note',
    ]);
    $estimateField = CustomField::factory()->create([
        'company_id' => $this->company->id,
        'model_type' => 'Estimate',
        'type' => 'Text',
        'name' => 'Owner Note',
    ]);

    $customerValue = CustomFieldValue::create([
        'custom_field_valuable_type' => $customer->getMorphClass(),
        'custom_field_valuable_id' => $customer->id,
        'type' => 'Text',
        'custom_field_id' => $customerField->id,
        'company_id' => $customerField->company_id,
        'string_answer' => 'poisoned',
    ]);
    $estimateValue = CustomFieldValue::create([
        'custom_field_valuable_type' => $estimate->getMorphClass(),
        'custom_field_valuable_id' => $estimate->id,
        'type' => 'Text',
        'custom_field_id' => $estimateField->id,
        'company_id' => $estimateField->company_id,
        'string_answer' => 'poisoned',
    ]);

    Artisan::call('custom-fields:audit-legacy', ['--delete' => true, '--force' => true]);

    expect(CustomFieldValue::find($customerValue->id))->toBeNull()
        ->and(CustomFieldValue::find($estimateValue->id))->toBeNull();
});

test('cleanup flushes the parent invoice cache for item-owned values', function () {
    [$otherCompany, $invoice] = poisonedFixture($this);
    $itemField = CustomField::factory()->create([
        'company_id' => $this->company->id,
        'model_type' => 'InvoiceItem',
        'type' => 'Text',
        'name' => 'Item Note',
    ]);
    $item = InvoiceItem::factory()->create([
        'company_id' => $otherCompany->id,
        'invoice_id' => $invoice->id,
    ]);
    $value = CustomFieldValue::create([
        'custom_field_valuable_type' => $item->getMorphClass(),
        'custom_field_valuable_id' => $item->id,
        'type' => 'Text',
        'custom_field_id' => $itemField->id,
        'company_id' => $itemField->company_id,
        'string_answer' => 'poisoned',
    ]);

    $key = \App\Models\Invoice::detailCacheKey('admin', $invoice->company_id, $invoice->id);
    \Illuminate\Support\Facades\Cache::put($key, ['stale' => true], 900);

    Artisan::call('custom-fields:audit-legacy', ['--delete' => true, '--force' => true]);

    expect(\Illuminate\Support\Facades\Cache::get($key))->toBeNull()
        ->and(CustomFieldValue::find($value->id))->toBeNull();
});

test('delete removes only reported rows', function () {
    [, , , , $poisoned, $clean] = poisonedFixture($this);

    Artisan::call('custom-fields:audit-legacy', ['--delete' => true, '--force' => true]);

    expect(CustomFieldValue::find($poisoned->id))->toBeNull()
        ->and(CustomFieldValue::find($clean->id))->not->toBeNull();
});
