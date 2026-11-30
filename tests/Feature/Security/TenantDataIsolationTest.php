<?php

use App\Http\Requests\DeleteEstimatesRequest;
use App\Http\Requests\DeleteExpensesRequest;
use App\Http\Requests\DeleteInvoiceRequest;
use App\Http\Requests\DeleteItemsRequest;
use App\Http\Requests\DeletePaymentsRequest;
use App\Http\Requests\DeleteUserRequest;
use App\Http\Requests\EstimatesRequest;
use App\Http\Requests\InvoicesRequest;
use App\Http\Requests\RecurringInvoiceRequest;
use App\Models\Company;
use App\Models\CompanySetting;
use App\Models\Currency;
use App\Models\Customer;
use App\Models\Estimate;
use App\Models\Expense;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\Item;
use App\Models\Note;
use App\Models\Payment;
use App\Models\Tax;
use App\Models\User;
use App\Policies\CustomerPolicy;
use App\Policies\NotePolicy;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Validator;
use Laravel\Sanctum\Sanctum;

use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;

beforeEach(function () {
    Artisan::call('db:seed', ['--class' => 'DatabaseSeeder', '--force' => true]);
    Artisan::call('db:seed', ['--class' => 'DemoSeeder', '--force' => true]);
});

test('bulk deletion requests reject foreign company identifiers', function () {
    $company = User::find(1)->companies()->first();
    $foreignCompany = Company::create([
        'name' => 'Foreign Corp',
        'owner_id' => User::find(1)->id,
        'slug' => 'foreign-corp-delete',
        'unique_hash' => 'foreign-corp-hash-delete',
    ]);

    $foreignInvoice = Invoice::factory()->create(['company_id' => $foreignCompany->id]);
    $foreignEstimate = Estimate::factory()->create(['company_id' => $foreignCompany->id]);
    $foreignExpense = Expense::factory()->create(['company_id' => $foreignCompany->id]);
    $foreignItem = Item::factory()->create(['company_id' => $foreignCompany->id]);
    $foreignPayment = Payment::factory()->create(['company_id' => $foreignCompany->id]);
    $foreignUser = User::factory()->create();

    // 1. DeleteInvoiceRequest
    $reqInvoice = DeleteInvoiceRequest::create('/api/v1/invoices/delete', 'POST', ['ids' => [$foreignInvoice->id]]);
    $reqInvoice->headers->set('company', $company->id);
    expect(Validator::make($reqInvoice->all(), $reqInvoice->rules())->fails())->toBeTrue();

    // 2. DeleteEstimatesRequest
    $reqEstimate = DeleteEstimatesRequest::create('/api/v1/estimates/delete', 'POST', ['ids' => [$foreignEstimate->id]]);
    $reqEstimate->headers->set('company', $company->id);
    expect(Validator::make($reqEstimate->all(), $reqEstimate->rules())->fails())->toBeTrue();

    // 3. DeleteExpensesRequest
    $reqExpense = DeleteExpensesRequest::create('/api/v1/expenses/delete', 'POST', ['ids' => [$foreignExpense->id]]);
    $reqExpense->headers->set('company', $company->id);
    expect(Validator::make($reqExpense->all(), $reqExpense->rules())->fails())->toBeTrue();

    // 4. DeleteItemsRequest
    $reqItem = DeleteItemsRequest::create('/api/v1/items/delete', 'POST', ['ids' => [$foreignItem->id]]);
    $reqItem->headers->set('company', $company->id);
    expect(Validator::make($reqItem->all(), $reqItem->rules())->fails())->toBeTrue();

    // 5. DeletePaymentsRequest
    $reqPayment = DeletePaymentsRequest::create('/api/v1/payments/delete', 'POST', ['ids' => [$foreignPayment->id]]);
    $reqPayment->headers->set('company', $company->id);
    expect(Validator::make($reqPayment->all(), $reqPayment->rules())->fails())->toBeTrue();

    // 6. DeleteUserRequest
    $reqUser = DeleteUserRequest::create('/api/v1/users/delete', 'POST', ['users' => [$foreignUser->id]]);
    $reqUser->headers->set('company', $company->id);
    expect(Validator::make($reqUser->all(), $reqUser->rules())->fails())->toBeTrue();
});

test('model query scopes do not bypass company predicates with orWhere', function () {
    $company = User::find(1)->companies()->first();
    $foreignCompany = Company::create([
        'name' => 'Foreign Corp Scopes',
        'owner_id' => User::find(1)->id,
        'slug' => 'foreign-corp-scopes',
        'unique_hash' => 'foreign-corp-hash-scopes',
    ]);

    $foreignInvoice = Invoice::factory()->create(['company_id' => $foreignCompany->id]);
    $foreignEstimate = Estimate::factory()->create(['company_id' => $foreignCompany->id]);
    $foreignExpense = Expense::factory()->create([
        'company_id' => $foreignCompany->id,
        'notes' => 'Secret foreign expense note',
    ]);
    $foreignItem = Item::factory()->create(['company_id' => $foreignCompany->id]);

    request()->headers->set('company', $company->id);

    expect(Invoice::whereCompany($company->id)->whereInvoice($foreignInvoice->id)->exists())->toBeFalse()
        ->and(Estimate::whereCompany($company->id)->whereEstimate($foreignEstimate->id)->exists())->toBeFalse()
        ->and(Expense::whereCompany($company->id)->whereExpense($foreignExpense->id)->exists())->toBeFalse()
        ->and(Expense::whereCompany($company->id)->whereSearch('Secret foreign')->exists())->toBeFalse()
        ->and(Item::whereCompany($company->id)->whereItem($foreignItem->id)->exists())->toBeFalse();
});

test('admin payment ID filters cannot return a foreign company payment', function () {
    $user = User::find(1);
    $company = $user->companies()->first();
    $foreignCompany = Company::create([
        'name' => 'Foreign Payment Filter Corp',
        'owner_id' => $user->id,
        'slug' => 'foreign-payment-filter-corp',
        'unique_hash' => 'foreign-payment-filter-hash',
    ]);
    $foreignCustomer = Customer::factory()->create(['company_id' => $foreignCompany->id]);
    $foreignPayment = Payment::factory()->create([
        'company_id' => $foreignCompany->id,
        'customer_id' => $foreignCustomer->id,
    ]);

    Sanctum::actingAs($user, ['*']);

    $response = getJson('/api/v1/payments?payment_id='.$foreignPayment->id, [
        'company' => $company->id,
    ])->assertOk();

    expect($response->json('data'))->toBeEmpty();
});

test('bulk exchange rate updates never mutate another company', function () {
    $user = User::find(1);
    $company = $user->companies()->first();
    $foreignCompany = Company::create([
        'name' => 'Foreign Bulk Corp',
        'owner_id' => $user->id,
        'slug' => 'foreign-bulk-corp',
        'unique_hash' => 'foreign-bulk-hash',
    ]);
    $currencyId = Currency::find(1)->id;

    CompanySetting::setSettings([
        'bulk_exchange_rate_configured' => 'NO',
    ], $company->id);

    $activeInvoice = Invoice::factory()->create([
        'company_id' => $company->id,
        'currency_id' => $currencyId,
        'exchange_rate' => 1,
    ]);
    $foreignInvoice = Invoice::factory()->create([
        'company_id' => $foreignCompany->id,
        'currency_id' => $currencyId,
        'exchange_rate' => 7,
    ]);
    $foreignItem = InvoiceItem::factory()->create([
        'invoice_id' => $foreignInvoice->id,
        'company_id' => $foreignCompany->id,
        'exchange_rate' => 7,
    ]);
    $foreignTax = Tax::factory()->create([
        'invoice_id' => $foreignInvoice->id,
        'company_id' => $foreignCompany->id,
        'currency_id' => $currencyId,
        'exchange_rate' => 7,
    ]);
    $activeEstimate = Estimate::factory()->create([
        'company_id' => $company->id,
        'currency_id' => $currencyId,
        'exchange_rate' => 1,
    ]);
    $foreignEstimate = Estimate::factory()->create([
        'company_id' => $foreignCompany->id,
        'currency_id' => $currencyId,
        'exchange_rate' => 7,
    ]);
    $activePayment = Payment::factory()->create([
        'company_id' => $company->id,
        'currency_id' => $currencyId,
        'exchange_rate' => 1,
    ]);
    $foreignPayment = Payment::factory()->create([
        'company_id' => $foreignCompany->id,
        'currency_id' => $currencyId,
        'exchange_rate' => 7,
    ]);

    Sanctum::actingAs($user, ['*']);

    postJson('/api/v1/currencies/bulk-update-exchange-rate', [
        'currencies' => [
            ['id' => $currencyId, 'exchange_rate' => 2],
        ],
    ], ['company' => $company->id])->assertOk();

    expect($activeInvoice->fresh()->exchange_rate)->toBe(2.0)
        ->and($activeEstimate->fresh()->exchange_rate)->toBe(2.0)
        ->and($activePayment->fresh()->exchange_rate)->toBe(2.0)
        ->and($foreignInvoice->fresh()->exchange_rate)->toBe(7.0)
        ->and($foreignEstimate->fresh()->exchange_rate)->toBe(7.0)
        ->and($foreignPayment->fresh()->exchange_rate)->toBe(7.0)
        ->and($foreignItem->fresh()->exchange_rate)->toBe(7)
        ->and($foreignTax->fresh()->exchange_rate)->toBe(7);
});

test('customer and note policies deny access to records from other companies', function () {
    $user = User::find(1);
    $foreignUser = User::factory()->create();
    $foreignCompany = Company::create([
        'name' => 'Foreign Policy Corp',
        'owner_id' => $foreignUser->id,
        'slug' => 'foreign-policy-corp',
        'unique_hash' => 'foreign-policy-hash',
    ]);

    $foreignCustomer = Customer::factory()->create(['company_id' => $foreignCompany->id]);
    $foreignNote = Note::factory()->create(['company_id' => $foreignCompany->id]);

    $customerPolicy = new CustomerPolicy();
    expect($customerPolicy->view($user, $foreignCustomer))->toBeFalse()
        ->and($customerPolicy->update($user, $foreignCustomer))->toBeFalse()
        ->and($customerPolicy->delete($user, $foreignCustomer))->toBeFalse()
        ->and($customerPolicy->restore($user, $foreignCustomer))->toBeFalse()
        ->and($customerPolicy->forceDelete($user, $foreignCustomer))->toBeFalse();

    $notePolicy = new NotePolicy();
    expect($notePolicy->manageNotes($user, $foreignNote))->toBeFalse()
        ->and($notePolicy->viewNotes($user, $foreignNote))->toBeFalse();
});

test('financial requests recalculate totals and strip mass assignment overrides', function () {
    $user = User::find(1);
    $company = $user->companies()->first();
    $customer = Customer::factory()->create(['company_id' => $company->id]);

    $request = InvoicesRequest::create('/api/v1/invoices', 'POST', [
        'customer_id' => $customer->id,
        'invoice_number' => 'INV-TEST-999',
        'invoice_date' => now()->format('Y-m-d'),
        'due_date' => now()->addDays(30)->format('Y-m-d'),
        'items' => [
            [
                'name' => 'Consulting',
                'quantity' => 2,
                'price' => 5000, // 50.00 each => subtotal 10000 (100.00)
            ],
        ],
        // Client attempt to forge total and due_amount to 1
        'sub_total' => 1,
        'total' => 1,
        'due_amount' => 1,
        'company_id' => 99999, // Attempt to forge company_id
    ]);
    $request->setUserResolver(fn () => $user);
    $request->headers->set('company', $company->id);

    $payload = $request->getInvoicePayload();

    expect($payload['sub_total'])->toBe(10000)
        ->and($payload['total'])->toBe(10000)
        ->and($payload['due_amount'])->toBe(10000)
        ->and((int) $payload['company_id'])->toBe($company->id);
});

test('financial requests reject foreign and missing item identifiers', function () {
    $user = User::find(1);
    $company = $user->companies()->first();
    $customer = Customer::factory()->create(['company_id' => $company->id]);
    $foreignCompany = Company::create([
        'name' => 'Foreign Item Company',
        'slug' => 'foreign-item-company',
    ]);
    $foreignItem = Item::factory()->create(['company_id' => $foreignCompany->id]);

    $invoicePayload = [
        'customer_id' => $customer->id,
        'invoice_number' => 'INV-RELATED-ID-TEST',
        'invoice_date' => now()->format('Y-m-d'),
        'due_date' => now()->addDays(30)->format('Y-m-d'),
        'discount_type' => 'fixed',
        'discount' => 0,
        'discount_val' => 0,
        'sub_total' => 100,
        'total' => 100,
        'tax' => 0,
        'template_name' => 'invoice1',
        'items' => [[
            'name' => 'Consulting',
            'quantity' => 1,
            'price' => 100,
        ]],
    ];

    foreach ([$foreignItem->id, 999999] as $itemId) {
        $request = InvoicesRequest::create('/api/v1/invoices', 'POST', [
            ...$invoicePayload,
            'invoice_number' => 'INV-RELATED-ID-'.$itemId,
            'items' => [[
                ...$invoicePayload['items'][0],
                'item_id' => $itemId,
            ]],
        ]);
        $request->headers->set('company', $company->id);
        $request->setUserResolver(fn () => $user);

        expect(Validator::make($request->all(), $request->rules())->fails())->toBeTrue();
    }

    $estimateRequest = EstimatesRequest::create('/api/v1/estimates', 'POST', [
        'customer_id' => $customer->id,
        'estimate_number' => 'EST-RELATED-ID-TEST',
        'estimate_date' => now()->format('Y-m-d'),
        'discount_type' => 'fixed',
        'discount' => 0,
        'discount_val' => 0,
        'sub_total' => 100,
        'total' => 100,
        'tax' => 0,
        'template_name' => 'estimate1',
        'items' => [[
            'name' => 'Consulting',
            'quantity' => 1,
            'price' => 100,
            'item_id' => $foreignItem->id,
        ]],
    ]);
    $estimateRequest->headers->set('company', $company->id);
    $estimateRequest->setUserResolver(fn () => $user);

    expect(Validator::make($estimateRequest->all(), $estimateRequest->rules())->fails())->toBeTrue();

    $recurringRequest = RecurringInvoiceRequest::create('/api/v1/recurring-invoices', 'POST', [
        'starts_at' => now()->format('Y-m-d'),
        'send_automatically' => false,
        'customer_id' => $customer->id,
        'discount' => 0,
        'discount_val' => 0,
        'sub_total' => 100,
        'total' => 100,
        'tax' => 0,
        'status' => 'ACTIVE',
        'frequency' => '* * 2 * *',
        'limit_by' => 'NONE',
        'items' => [[
            'item_id' => $foreignItem->id,
        ]],
    ]);
    $recurringRequest->headers->set('company', $company->id);
    $recurringRequest->setUserResolver(fn () => $user);

    expect(Validator::make($recurringRequest->all(), $recurringRequest->rules())->fails())->toBeTrue();
});

test('estimate state machine rejects invalid status transitions', function () {
    $estimate = new Estimate(['status' => Estimate::STATUS_DRAFT]);

    expect($estimate->canTransitionTo(Estimate::STATUS_SENT))->toBeTrue()
        ->and($estimate->canTransitionTo(Estimate::STATUS_ACCEPTED))->toBeFalse();

    $sentEstimate = new Estimate(['status' => Estimate::STATUS_SENT]);
    expect($sentEstimate->canTransitionTo(Estimate::STATUS_VIEWED))->toBeTrue()
        ->and($sentEstimate->canTransitionTo(Estimate::STATUS_ACCEPTED))->toBeTrue()
        ->and($sentEstimate->canTransitionTo(Estimate::STATUS_DRAFT))->toBeFalse();

    $acceptedEstimate = new Estimate(['status' => Estimate::STATUS_ACCEPTED]);
    expect($acceptedEstimate->canTransitionTo(Estimate::STATUS_DRAFT))->toBeFalse()
        ->and($acceptedEstimate->canTransitionTo(Estimate::STATUS_SENT))->toBeFalse();
});
