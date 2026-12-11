<?php

use App\Models\CompanySetting;
use App\Models\Currency;
use App\Models\Customer;
use App\Models\Estimate;
use App\Models\EstimateItem;
use App\Models\ExchangeRateLog;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\Payment;
use App\Models\RecurringInvoice;
use App\Models\Tax;
use App\Models\TaxType;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Validator;
use Laravel\Sanctum\Sanctum;

use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;

beforeEach(function () {
    Artisan::call('db:seed', ['--class' => 'DatabaseSeeder', '--force' => true]);
    Artisan::call('db:seed', ['--class' => 'DemoSeeder', '--force' => true]);

    $user = User::find(1);
    $this->company = $user->companies()->first();
    $this->withHeaders(['company' => $this->company->id]);
    Sanctum::actingAs($user, ['*']);
});

test('bulk exchange rate uses discount value and correct tax base', function () {
    CompanySetting::setSettings(['bulk_exchange_rate_configured' => 'NO'], $this->company->id);

    $currency = Currency::first();
    $customer = Customer::factory()->create([
        'company_id' => $this->company->id,
        'currency_id' => $currency->id,
    ]);
    $taxType = TaxType::factory()->create(['company_id' => $this->company->id]);

    $invoice = Invoice::factory()->create([
        'company_id' => $this->company->id,
        'customer_id' => $customer->id,
        'currency_id' => $currency->id,
        'sub_total' => 100,
        'discount_val' => 20,
        'total' => 80,
        'due_amount' => 80,
        'tax' => 10,
    ]);
    $item = InvoiceItem::factory()->create([
        'company_id' => $this->company->id,
        'invoice_id' => $invoice->id,
        'price' => 100,
        'total' => 100,
        'tax' => 10,
    ]);
    $item->taxes()->create([
        'company_id' => $this->company->id,
        'tax_type_id' => $taxType->id,
        'amount' => 10,
        'percent' => 10,
        'name' => 'VAT',
    ]);

    postJson('/api/v1/currencies/bulk-update-exchange-rate', [
        'currencies' => [['id' => $currency->id, 'exchange_rate' => 1.5]],
    ])->assertOk();

    $invoice->refresh();
    expect((float) $invoice->base_discount_val)->toEqual(30.0);

    $tax = Tax::where('invoice_item_id', $item->id)->first();
    expect((float) $tax->exchange_rate)->toEqual(1.5)
        ->and((float) $tax->base_amount)->toEqual(15.0);
});

test('estimate conversion persists base due amount and one document number', function () {
    $estimateData = Estimate::factory()->raw([
        'estimate_number' => 'EST-000006',
        'tax_per_item' => 'YES',
        'items' => [EstimateItem::factory()->raw(['taxes' => [Tax::factory()->raw()]])],
    ]);

    $estimateId = postJson('api/v1/estimates', $estimateData)->assertStatus(201)->json('data.id');
    $response = postJson("api/v1/estimates/{$estimateId}/convert-to-invoice")->assertStatus(200);

    $invoice = Invoice::find($response->json('data.id'));

    expect($invoice->base_due_amount)->not->toBeNull()
        ->and((float) $invoice->base_due_amount)->toEqual((float) $invoice->total * (float) $invoice->exchange_rate)
        ->and($invoice->invoice_number)->toEqual($invoice->reference_number);
});

test('generate payment uses full date, due amount, and rejects a zero due invoice', function () {
    $invoice = Invoice::factory()->create([
        'company_id' => $this->company->id,
        'total' => 100,
        'due_amount' => 40,
        'exchange_rate' => 1,
    ]);
    $tx = Transaction::create([
        'company_id' => $this->company->id,
        'invoice_id' => $invoice->id,
        'type' => 'Payment',
        'status' => 'SUCCESS',
        'transaction_date' => now(),
    ]);

    $payment = Payment::generatePayment($tx);

    expect($payment->payment_date->format('Y-m-d'))->toEqual(today()->format('Y-m-d'))
        ->and((int) $payment->amount)->toEqual(40);

    $invoice->refresh();
    expect((int) $invoice->due_amount)->toEqual(0);

    $paid = Invoice::factory()->create([
        'company_id' => $this->company->id,
        'total' => 50,
        'due_amount' => 0,
        'exchange_rate' => 1,
    ]);
    $paidTx = Transaction::create([
        'company_id' => $this->company->id,
        'invoice_id' => $paid->id,
        'type' => 'Payment',
        'status' => 'SUCCESS',
        'transaction_date' => now(),
    ]);

    expect(fn () => Payment::generatePayment($paidTx))->toThrow(RuntimeException::class);
});

test('recurring next invoice date advances from the previous date', function () {
    $recurring = RecurringInvoice::factory()->create([
        'company_id' => $this->company->id,
        'frequency' => '0 0 * * *',
        'starts_at' => '2026-01-01 00:00:00',
        'next_invoice_at' => null,
    ]);

    $recurring->updateNextInvoiceDate();
    $first = $recurring->fresh()->next_invoice_at;

    $recurring->updateNextInvoiceDate();
    $second = $recurring->fresh()->next_invoice_at;

    expect($second)->toBeGreaterThan($first);
});

test('same-currency estimate defaults the exchange rate to one', function () {
    $currencyId = (int) CompanySetting::getSetting('currency', $this->company->id);
    $customer = Customer::factory()->create([
        'company_id' => $this->company->id,
        'currency_id' => $currencyId,
    ]);
    $payload = Estimate::factory()->raw([
        'company_id' => $this->company->id,
        'customer_id' => $customer->id,
        'items' => [EstimateItem::factory()->raw()],
    ]);
    unset($payload['currency_id'], $payload['exchange_rate']);

    $id = postJson('api/v1/estimates', $payload)->assertStatus(201)->json('data.id');
    $estimate = Estimate::find($id);

    expect((float) $estimate->exchange_rate)->toEqual(1.0)
        ->and((float) $estimate->base_total)->toEqual((float) $estimate->total);
});

test('same-currency payment defaults the exchange rate to one', function () {
    $currencyId = (int) CompanySetting::getSetting('currency', $this->company->id);
    $customer = Customer::factory()->create([
        'company_id' => $this->company->id,
        'currency_id' => $currencyId,
    ]);
    $invoice = Invoice::factory()->create([
        'company_id' => $this->company->id,
        'customer_id' => $customer->id,
        'currency_id' => $currencyId,
        'due_amount' => 25,
        'total' => 25,
    ]);
    $payload = Payment::factory()->raw([
        'company_id' => $this->company->id,
        'customer_id' => $customer->id,
        'invoice_id' => $invoice->id,
        'amount' => 25,
    ]);
    unset($payload['currency_id'], $payload['exchange_rate']);

    $id = postJson('api/v1/payments', $payload)->assertStatus(201)->json('data.id');
    $payment = Payment::find($id);

    expect((float) $payment->exchange_rate)->toEqual(1.0)
        ->and((float) $payment->base_amount)->toEqual(25.0);
});

test('unknown report hash returns not found', function () {
    getJson('/reports/expenses/not-a-real-hash')->assertNotFound();
});

test('customer creator resolves to a user', function () {
    $user = User::find(1);
    $customer = Customer::factory()->create([
        'company_id' => $this->company->id,
        'creator_id' => $user->id,
    ]);

    expect($customer->creator)->toBeInstanceOf(User::class)
        ->and($customer->creator->id)->toEqual($user->id);
});

test('exchange rate log factory assigns company and base currency correctly', function () {
    $log = ExchangeRateLog::factory()->create();

    expect((int) $log->company_id)->toEqual((int) User::find(1)->companies()->first()->id)
        ->and((int) $log->base_currency_id)->toEqual((int) Currency::find(1)->id);
});

test('module resource was removed', function () {
    expect(file_exists(app_path('Http/Resources/ModuleResource.php')))->toBeFalse();
});

test('unknown mail driver fails validation by default', function () {
    $request = new \App\Http\Requests\MailEnvironmentRequest();
    $request->merge(['mail_driver' => 'unexpected-driver']);

    $validator = Validator::make($request->all(), $request->rules());

    expect($validator->fails())->toBeTrue();
});
