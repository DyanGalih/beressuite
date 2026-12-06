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
use App\Models\CustomField;
use App\Models\Estimate;
use App\Models\ExchangeRateProvider;
use App\Models\Expense;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\Item;
use App\Models\Note;
use App\Models\Payment;
use App\Models\Tax;
use App\Models\User;
use App\Policies\CustomerPolicy;
use App\Policies\CustomFieldPolicy;
use App\Policies\ExchangeRateProviderPolicy;
use App\Policies\NotePolicy;
use App\Traits\AuthorizesActiveCompany;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Validator;
use Laravel\Sanctum\Sanctum;

use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;

use Silber\Bouncer\BouncerFacade;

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

// Guards the AuthorizesActiveCompany extraction: membership covers both companies here,
// so active-company equality is the only thing that can deny these records.
test('policies sharing the active-company check all deny a foreign record', function () {
    $user = User::find(1);
    $companyA = $user->companies()->first();

    $companyB = Company::create([
        'name' => 'Active Company Corp',
        'owner_id' => $user->id,
        'slug' => 'active-company-corp',
        'unique_hash' => 'active-company-hash',
    ]);
    $user->companies()->attach($companyB->id);

    BouncerFacade::scope()->to($companyB->id);
    BouncerFacade::allow($user)->everything();
    BouncerFacade::scope()->to($companyA->id);

    $foreignCustomField = CustomField::factory()->create(['company_id' => $companyB->id]);
    $foreignProvider = ExchangeRateProvider::factory()->create(['company_id' => $companyB->id]);
    $foreignCustomer = Customer::factory()->create(['company_id' => $companyB->id]);
    $foreignNote = Note::factory()->create(['company_id' => $companyB->id]);

    request()->headers->set('company', $companyA->id);

    expect((new CustomFieldPolicy())->view($user, $foreignCustomField))->toBeFalse()
        ->and((new CustomFieldPolicy())->update($user, $foreignCustomField))->toBeFalse()
        ->and((new CustomFieldPolicy())->delete($user, $foreignCustomField))->toBeFalse()
        ->and((new ExchangeRateProviderPolicy())->view($user, $foreignProvider))->toBeFalse()
        ->and((new CustomerPolicy())->view($user, $foreignCustomer))->toBeFalse()
        ->and((new NotePolicy())->viewNotes($user, $foreignNote))->toBeFalse()
        ->and((new NotePolicy())->manageNotes($user, $foreignNote))->toBeFalse();
});

// Covers the 10.1/10.2/10.5 rollout of the shared owner at the boundary that owns the
// rule. Asserted through the trait rather than through the policies on purpose: Bouncer
// grants in this fixture are not reliable enough to tell a tenant denial from a permission
// denial, and the policies themselves are exercised end-to-end by ApiTokensTest.
test('the shared active-company owner separates membership from active company', function () {
    $user = User::find(1);
    $companyA = $user->companies()->first();

    $companyB = Company::create([
        'name' => 'Foreign Aggregate Corp',
        'owner_id' => $user->id,
        'slug' => 'foreign-aggregate-corp',
        'unique_hash' => 'foreign-aggregate-hash',
    ]);
    $user->companies()->attach($companyB->id);

    // The trait owns this rule, so it is asserted directly with no Bouncer grant in the
    // path: a policy-level assertion here cannot tell a tenant denial from a permission
    // denial, and the policies themselves are covered end-to-end by ApiTokensTest.
    $gate = new class () {
        use AuthorizesActiveCompany;

        public function model(User $user, ?object $model): bool
        {
            return $this->withinActiveCompany($user, $model);
        }

        public function id(User $user, int|string|null $companyId): bool
        {
            return $this->activeCompanyMatches($user, $companyId);
        }
    };

    $stranger = Company::create([
        'name' => 'Stranger Corp',
        'slug' => 'stranger-corp',
        'unique_hash' => 'stranger-corp-hash',
    ]);

    $invoice = Invoice::factory()->create(['company_id' => $companyB->id]);

    // The record's own company is active: allowed.
    request()->headers->set('company', $companyB->id);
    expect($gate->model($user, $invoice))->toBeTrue()
        ->and($gate->id($user, $companyB->id))->toBeTrue();

    // A different company is active although the user belongs to both: denied. This is the
    // case a membership-only check lets straight through.
    request()->headers->set('company', $companyA->id);
    expect($gate->model($user, $invoice))->toBeFalse()
        ->and($gate->id($user, $companyB->id))->toBeFalse();

    // No active company: membership decides, which is the behaviour before this change.
    request()->headers->remove('company');
    expect($gate->model($user, $invoice))->toBeTrue()
        ->and($gate->id($user, $stranger->id))->toBeFalse()
        ->and($gate->id($user, null))->toBeFalse();
});

// 10.5/10.6: the report endpoints carry no company middleware, so nothing normalises the
// company header there. A pinned token must therefore be bounded by its own pin rather than
// by whatever header the caller sends — the forged-header assertion below is what proves the
// ordering, and it was missing when this test first landed, which let a real bypass pass.
test('a token pinned to one company cannot read another company report', function () {
    $user = User::find(1);
    $companyA = $user->companies()->first();

    $companyB = Company::factory()->create();
    $companyB->setupDefaultData();
    $user->companies()->attach($companyB->id);

    foreach ([$companyA->id, $companyB->id] as $scopeId) {
        BouncerFacade::scope()->to($scopeId);
        BouncerFacade::allow($user)->everything();
    }

    $issued = $user->createToken('Report Pin', ['reports:read']);
    $issued->accessToken->forceFill(['company_id' => $companyA->id])->save();
    $bearer = $issued->plainTextToken;

    $this->withToken($bearer)
        ->getJson("/reports/profit-loss/{$companyB->unique_hash}")
        ->assertForbidden();

    // The pinned company must outrank a caller-supplied header on routes that have no
    // CompanyMiddleware. Before that ordering was fixed, naming the target company in the
    // header made it the active company, so the equality check passed and the report served.
    $forged = $this->withToken($bearer)
        ->getJson("/reports/profit-loss/{$companyB->unique_hash}", ['company' => (string) $companyB->id]);

    expect($forged->status())->toBe(403);

    $own = $this->withToken($bearer)
        ->getJson("/reports/profit-loss/{$companyA->unique_hash}");

    expect($own->status())->not->toBe(403);
});

// 10.3 and 10.4: clone and convert authorize the destination but previously ignored the
// source record. The same-company happy paths live in InvoiceTest "clone invoice" and
// EstimateTest's convert case, so only the foreign-document denial and the absence of any
// destination are asserted here.
test('a token pinned to one company cannot clone or convert another company document', function () {
    $user = User::find(1);
    $companyA = $user->companies()->first();

    $companyB = Company::factory()->create();
    $companyB->setupDefaultData();
    $user->companies()->attach($companyB->id);

    foreach ([$companyA->id, $companyB->id] as $scopeId) {
        BouncerFacade::scope()->to($scopeId);
        BouncerFacade::allow($user)->everything();
    }

    $foreignInvoice = Invoice::factory()->create(['company_id' => $companyB->id]);
    $foreignEstimate = Estimate::factory()->create(['company_id' => $companyB->id]);

    $issued = $user->createToken('Clone Convert Pin', [
        'invoices:read', 'invoices:write', 'estimates:read', 'estimates:write',
    ]);
    $issued->accessToken->forceFill(['company_id' => $companyA->id])->save();
    $bearer = $issued->plainTextToken;

    $invoiceCount = Invoice::withoutGlobalScopes()->count();

    $this->withToken($bearer)
        ->postJson("/api/v1/invoices/{$foreignInvoice->id}/clone")
        ->assertForbidden();

    $this->withToken($bearer)
        ->postJson("/api/v1/estimates/{$foreignEstimate->id}/convert-to-invoice")
        ->assertForbidden();

    expect(Invoice::withoutGlobalScopes()->count())->toBe($invoiceCount)
        ->and($foreignInvoice->fresh()->company_id)->toBe($companyB->id)
        ->and($foreignEstimate->fresh()->company_id)->toBe($companyB->id);
});

// End-to-end proof of the same rule through a real pinned token, where the ability grants
// are known to work: the second half shows the denial is tenant-driven, not permission-driven.
test('a token pinned to one company is denied a foreign invoice but keeps its own', function () {
    $user = User::find(1);
    $companyA = $user->companies()->first();

    $companyB = Company::create([
        'name' => 'Foreign Invoice Corp',
        'owner_id' => $user->id,
        'slug' => 'foreign-invoice-corp',
        'unique_hash' => 'foreign-invoice-hash',
    ]);
    $user->companies()->attach($companyB->id);

    foreach ([$companyA->id, $companyB->id] as $scopeId) {
        BouncerFacade::scope()->to($scopeId);
        BouncerFacade::allow($user)->everything();
    }

    $ownInvoice = Invoice::factory()->create(['company_id' => $companyA->id]);
    $foreignInvoice = Invoice::factory()->create(['company_id' => $companyB->id]);

    $issued = $user->createToken('Invoice Pin', ['invoices:read']);
    $issued->accessToken->forceFill(['company_id' => $companyA->id])->save();

    $this->withToken($issued->plainTextToken)
        ->getJson("/api/v1/invoices/{$ownInvoice->id}")
        ->assertOk();

    $this->withToken($issued->plainTextToken)
        ->getJson("/api/v1/invoices/{$foreignInvoice->id}", ['company' => (string) $companyA->id])
        ->assertForbidden();
});
