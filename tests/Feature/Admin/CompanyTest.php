<?php

use App\Http\Controllers\V1\Admin\Company\CompaniesController;
use App\Http\Requests\CompaniesRequest;
use App\Models\Company;
use App\Models\Customer;
use App\Models\Estimate;
use App\Models\EstimateItem;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\RecurringInvoice;
use App\Models\User;
use Illuminate\Support\Facades\Artisan;
use Laravel\Sanctum\Sanctum;

use function Pest\Laravel\getJson;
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

test('store user using a form request', function () {
    $this->assertActionUsesFormRequest(
        CompaniesController::class,
        'store',
        CompaniesRequest::class
    );
});

test('store company', function () {
    $company = Company::factory()->raw([
        'currency' => 12,
        'address' => [
            'country_id' => 12
        ]
    ]);

    postJson('/api/v1/companies', $company)
        ->assertStatus(201);

    $company = collect($company)
        ->only([
            'name'
        ])
        ->toArray();

    $this->assertDatabaseHas('companies', $company);
});

test('delete company', function () {
    postJson('/api/v1/companies/delete', ["xyz"])
        ->assertStatus(422);
});

test('transfer ownership', function () {
    $company = User::findOrFail(1)->companies()->firstOrFail();

    $user = User::factory()->create();
    $user->companies()->attach($company->id);

    postJson('/api/v1/transfer/ownership/'.$user->id)
        ->assertOk();
});

test('transfer ownership rejects non-members and missing users without changing the owner', function () {
    $company = User::findOrFail(1)->companies()->firstOrFail();
    $ownerId = $company->owner_id;
    $foreignUser = User::factory()->create();

    postJson('/api/v1/transfer/ownership/'.$foreignUser->id)
        ->assertStatus(422)
        ->assertJsonValidationErrors(['user']);

    expect($company->fresh()->owner_id)->toBe($ownerId);

    postJson('/api/v1/transfer/ownership/999999')
        ->assertNotFound();

    expect($company->fresh()->owner_id)->toBe($ownerId);
});

test('get companies', function () {
    getJson('/api/v1/companies')
        ->assertOk();
});

test('bootstrap loads company address', function () {
    $company = Company::find(1);
    $company->address()->create([
        'name' => 'Main Office',
        'address_street_1' => '123 Main St',
    ]);

    $response = getJson('/api/v1/bootstrap');

    $response->assertOk()
        ->assertJsonStructure([
            'current_company' => [
                'id',
                'name',
                'address' => [
                    'name',
                    'address_street_1',
                ],
            ],
            'companies' => [
                '*' => [
                    'id',
                    'address',
                ],
            ],
        ]);
});

test('delete company with invoices and line items under strict mode deletes cleanly within transaction', function () {
    $user = User::find(1);
    $company = Company::factory()->create([
        'owner_id' => $user->id,
    ]);
    $user->companies()->attach($company->id);

    $customer = Customer::factory()->create(['company_id' => $company->id]);
    $invoice1 = Invoice::factory()->create([
        'company_id' => $company->id,
        'customer_id' => $customer->id,
    ]);
    InvoiceItem::factory()->count(2)->create([
        'company_id' => $company->id,
        'invoice_id' => $invoice1->id,
    ]);

    $invoice2 = Invoice::factory()->create([
        'company_id' => $company->id,
        'customer_id' => $customer->id,
    ]);
    InvoiceItem::factory()->count(2)->create([
        'company_id' => $company->id,
        'invoice_id' => $invoice2->id,
    ]);

    $estimate = Estimate::factory()->create([
        'company_id' => $company->id,
        'customer_id' => $customer->id,
    ]);
    EstimateItem::factory()->count(2)->create([
        'company_id' => $company->id,
        'estimate_id' => $estimate->id,
    ]);

    $recurringInvoice = RecurringInvoice::factory()->create([
        'company_id' => $company->id,
        'customer_id' => $customer->id,
    ]);
    InvoiceItem::factory()->count(2)->create([
        'company_id' => $company->id,
        'recurring_invoice_id' => $recurringInvoice->id,
    ]);

    $response = $this->withHeaders(['company' => $company->id])
        ->postJson('/api/v1/companies/delete', [
            'name' => $company->name,
        ]);

    $response->assertOk();
    $this->assertDatabaseMissing('companies', ['id' => $company->id]);
    $this->assertDatabaseMissing('invoices', ['company_id' => $company->id]);
    $this->assertDatabaseMissing('invoice_items', ['company_id' => $company->id]);
    $this->assertDatabaseMissing('estimates', ['company_id' => $company->id]);
    $this->assertDatabaseMissing('recurring_invoices', ['company_id' => $company->id]);
});
