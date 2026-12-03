<?php

use App\Models\Estimate;
use App\Models\Expense;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\RecurringInvoice;
use App\Models\User;
use Illuminate\Support\Facades\Artisan;
use Laravel\Sanctum\Sanctum;

use function Pest\Laravel\getJson;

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

function documentTimestampModel(string $type): string
{
    return match ($type) {
        'invoice' => Invoice::class,
        'estimate' => Estimate::class,
        'payment' => Payment::class,
        'expense' => Expense::class,
        'recurring-invoice' => RecurringInvoice::class,
    };
}

function documentTimestampResource(string $type): string
{
    return match ($type) {
        'invoice' => 'invoices',
        'estimate' => 'estimates',
        'payment' => 'payments',
        'expense' => 'expenses',
        'recurring-invoice' => 'recurring-invoices',
    };
}

dataset('document timestamps', [
    'invoice' => ['invoice'],
    'estimate' => ['estimate'],
    'payment' => ['payment'],
    'expense' => ['expense'],
    'recurring-invoice' => ['recurring-invoice'],
]);

it('returns the modification timestamp on a document detail response', function (string $type) {
    $model = documentTimestampModel($type)::factory()->create();

    $response = getJson('api/v1/'.documentTimestampResource($type).'/'.$model->id);

    $response->assertOk();
    expect($response->json('data.updated_at'))->toBeString()->not->toBeEmpty();
    expect($response->json('data.updated_at'))
        ->toBe(documentTimestampModel($type)::find($model->id)->updated_at->toJson());
})->with('document timestamps');

it('adds the timestamp without changing the existing detail shape', function (string $type) {
    $model = documentTimestampModel($type)::factory()->create();

    $response = getJson('api/v1/'.documentTimestampResource($type).'/'.$model->id);

    $response->assertOk();
    expect($response->json('data.id'))->toBe($model->id);
    expect($response->json('data.customer_id'))->toBe($model->customer_id);
    expect($response->json())->toHaveKey('data.updated_at');
})->with('document timestamps');
