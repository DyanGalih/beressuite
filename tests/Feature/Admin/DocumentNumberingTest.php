<?php

use App\Actions\Estimate\CreateEstimate;
use App\Actions\Invoice\CreateInvoice;
use App\Actions\Payment\CreatePayment;
use App\Models\Company;
use App\Models\Customer;
use App\Models\Estimate;
use App\Models\EstimateItem;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\Payment;
use App\Models\PaymentMethod;
use App\Models\Tax;
use App\Models\Transaction;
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
    Sanctum::actingAs($user, ['*']);
});

function documentNumberingPayload(string $type): array
{
    return match ($type) {
        'invoice' => Invoice::factory()->raw([
            'items' => [InvoiceItem::factory()->raw()],
            'taxes' => [Tax::factory()->raw()],
        ]),
        'estimate' => Estimate::factory()->raw([
            'items' => [EstimateItem::factory()->raw()],
            'taxes' => [Tax::factory()->raw()],
        ]),
        'payment' => Payment::factory()->raw([
            'invoice_id' => null,
            'exchange_rate' => 1,
        ]),
    };
}

function documentNumberingEndpoint(string $type): string
{
    return "/api/v1/{$type}s";
}

function documentNumberingField(string $type): string
{
    return "{$type}_number";
}

function documentNumberingModel(string $type): string
{
    return match ($type) {
        'invoice' => Invoice::class,
        'estimate' => Estimate::class,
        'payment' => Payment::class,
    };
}

function createCustomDocument(string $type, array $payload, int|string $companyId): Invoice|Estimate|Payment
{
    return match ($type) {
        'invoice' => app(CreateInvoice::class)($payload),
        'estimate' => app(CreateEstimate::class)($payload),
        'payment' => app(CreatePayment::class)($payload, $companyId),
    };
}

dataset('numbered documents', [
    'invoice' => ['invoice', 'invoice_number'],
    'estimate' => ['estimate', 'estimate_number'],
    'payment' => ['payment', 'payment_number'],
]);

it('generates a number when a document number is omitted', function (string $type, string $field) {
    $payload = documentNumberingPayload($type);
    unset($payload[$field]);

    $response = postJson(documentNumberingEndpoint($type), $payload);

    $response->assertCreated();
    expect($response->json("data.$field"))->toBeString()->not->toBeEmpty();
    expect($response->json("data.$field"))->toBe(
        documentNumberingModel($type)::findOrFail($response->json('data.id'))->{$field}
    );
})->with('numbered documents');

it('ignores a client number unless custom mode is enabled', function (string $type, string $field) {
    $payload = documentNumberingPayload($type);
    $clientNumber = 'CLIENT-SUPPLIED-'.$type;
    $payload[$field] = $clientNumber;

    $response = postJson(documentNumberingEndpoint($type), $payload);

    $response->assertCreated();
    expect($response->json("data.$field"))->not->toBe($clientNumber);
})->with('numbered documents');

it('preserves an explicitly enabled custom number', function (string $type, string $field) {
    $payload = documentNumberingPayload($type);
    $customNumber = 'CUSTOM-'.$type.'-EXACT';
    $payload['use_custom_number'] = true;
    $payload[$field] = $customNumber;

    $response = postJson(documentNumberingEndpoint($type), $payload);

    $response->assertCreated()
        ->assertJsonPath("data.$field", $customNumber);
})->with('numbered documents');

it('rejects an enabled custom mode without a number and creates no row', function (string $type, string $field) {
    $payload = documentNumberingPayload($type);
    $payload['use_custom_number'] = true;
    unset($payload[$field]);

    $model = documentNumberingModel($type);
    $companyId = User::find(1)->companies()->first()->id;
    $count = $model::whereCompany($companyId)->count();

    $response = postJson(documentNumberingEndpoint($type), $payload);

    $response->assertStatus(422)
        ->assertJsonValidationErrors([$field]);
    expect($model::whereCompany($companyId)->count())->toBe($count);
})->with('numbered documents');

it('rejects a duplicate custom number within the company', function (string $type, string $field) {
    $customNumber = 'DUPLICATE-'.$type.'-NUMBER';
    $model = documentNumberingModel($type);
    $companyId = User::find(1)->companies()->first()->id;
    $model::factory()->create([
        'company_id' => $companyId,
        $field => $customNumber,
    ]);

    $payload = documentNumberingPayload($type);
    $payload['use_custom_number'] = true;
    $payload[$field] = $customNumber;

    $response = postJson(documentNumberingEndpoint($type), $payload);

    $response->assertStatus(422)
        ->assertJsonValidationErrors([$field]);
})->with('numbered documents');

it('allows the same custom number in a different company', function (string $type, string $field) {
    $customNumber = 'ISOLATED-'.$type.'-NUMBER';
    $payload = documentNumberingPayload($type);
    $payload['use_custom_number'] = true;
    $payload[$field] = $customNumber;

    postJson(documentNumberingEndpoint($type), $payload)->assertCreated();

    $otherCompany = Company::factory()->create();
    $otherCustomer = Customer::factory()->create([
        'company_id' => $otherCompany->id,
    ]);

    $payload = documentNumberingPayload($type);
    $payload['customer_id'] = $otherCustomer->id;
    $payload['use_custom_number'] = true;
    $payload[$field] = $customNumber;
    if ($type === 'payment') {
        $payload['payment_method_id'] = PaymentMethod::factory()->create([
            'company_id' => $otherCompany->id,
        ])->id;
    }

    $document = createCustomDocument($type, [
        ...$payload,
        'company_id' => $otherCompany->id,
    ], $otherCompany->id);

    expect($document->{$field})->toBe($customNumber);
})->with('numbered documents');

it('rolls back document creation when post-create work fails', function (string $type, string $field) {
    $payload = documentNumberingPayload($type);
    $customNumber = 'ROLLBACK-'.$type.'-NUMBER';
    $payload['use_custom_number'] = true;
    $payload[$field] = $customNumber;

    $model = documentNumberingModel($type);
    $companyId = User::find(1)->companies()->first()->id;
    $count = $model::whereCompany($companyId)->count();

    // CreateInvoice now rejects invalid custom-field ids with a 422 before the
    // legacy null-property ErrorException; estimates/payments keep the old path.
    // Any thrown exception must still roll the creation back (asserted below).
    $thrown = null;

    try {
        $invalidCustomFields = [['id' => PHP_INT_MAX, 'value' => 'invalid']];

        match ($type) {
            'invoice' => app(CreateInvoice::class)($payload, [], [], $invalidCustomFields),
            'estimate' => app(CreateEstimate::class)($payload, [], [], $invalidCustomFields),
            'payment' => app(CreatePayment::class)($payload, $companyId, $invalidCustomFields),
        };
    } catch (\Throwable $e) {
        $thrown = $e;
    }

    expect($thrown instanceof \ErrorException
        || $thrown instanceof \Illuminate\Validation\ValidationException)->toBeTrue();

    expect($model::whereCompany($companyId)->count())->toBe($count);
    expect($model::whereCompany($companyId)->where($field, $customNumber)->exists())->toBeFalse();
})->with('numbered documents');

it('generates a payment number for transaction-created payments', function () {
    $invoice = Invoice::factory()->create([
        'due_amount' => 100,
        'exchange_rate' => 1,
        'total' => 100,
    ]);
    $transaction = Transaction::createTransaction([
        'status' => Transaction::SUCCESS,
        'transaction_date' => now(),
        'company_id' => $invoice->company_id,
        'invoice_id' => $invoice->id,
    ]);

    $payment = Payment::generatePayment($transaction);

    expect($payment->payment_number)->toBeString()->not->toBeEmpty();
    $this->assertDatabaseHas('payments', [
        'id' => $payment->id,
        'payment_number' => $payment->payment_number,
        'company_id' => $invoice->company_id,
    ]);
});
