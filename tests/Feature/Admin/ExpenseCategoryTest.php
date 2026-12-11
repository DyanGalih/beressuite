<?php

use App\Http\Controllers\V1\Admin\Expense\ExpenseCategoriesController;
use App\Http\Requests\ExpenseCategoryRequest;
use App\Models\ExpenseCategory;
use App\Models\User;
use App\Policies\ExpenseCategoryPolicy;
use Illuminate\Support\Facades\Artisan;
use Laravel\Sanctum\Sanctum;

use function Pest\Laravel\deleteJson;
use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;
use function Pest\Laravel\putJson;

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

test('get categories', function () {
    $response = getJson('api/v1/categories');

    $response->assertOk();
});

test('create category', function () {
    $category = ExpenseCategory::factory()->raw();

    $response = postJson('api/v1/categories', $category);

    $response->assertStatus(201);

    $this->assertDatabaseHas('expense_categories', [
        'name' => $category['name'],
        'description' => $category['description'],
    ]);
});

test('store validates using a form request', function () {
    $this->assertActionUsesFormRequest(
        ExpenseCategoriesController::class,
        'store',
        ExpenseCategoryRequest::class
    );
});

test('get category', function () {
    $category = ExpenseCategory::factory()->create();

    getJson("api/v1/categories/{$category->id}")->assertOk();
});

test('update category', function () {
    $category = ExpenseCategory::factory()->create();

    $category2 = ExpenseCategory::factory()->raw();

    putJson('api/v1/categories/'.$category->id, $category2)->assertOk();

    $this->assertDatabaseHas('expense_categories', [
        'id' => $category->id,
        'name' => $category2['name'],
        'description' => $category2['description'],
    ]);
});

test('update validates using a form request', function () {
    $this->assertActionUsesFormRequest(
        ExpenseCategoriesController::class,
        'update',
        ExpenseCategoryRequest::class
    );
});

test('delete category', function () {
    $category = ExpenseCategory::factory()->create();

    deleteJson('api/v1/categories/'.$category->id)
        ->assertOk()
        ->assertJson([
            'success' => true,
        ]);

    $this->assertModelMissing($category);
});

test('view-only users cannot create expense categories', function () {
    $owner = User::find(1);
    $company = $owner->companies()->first();
    $user = User::factory()->create(['role' => 'user']);
    $user->companies()->attach($company->id);

    Sanctum::actingAs($user, ['*']);

    postJson('api/v1/categories', [
        'name' => 'Read-only category',
        'description' => 'must be rejected',
    ])->assertForbidden();
});

test('view-only users cannot mutate expense categories through any policy write method', function () {
    $owner = User::find(1);
    $company = $owner->companies()->first();
    $user = User::factory()->create(['role' => 'user']);
    $user->companies()->attach($company->id);
    $category = ExpenseCategory::factory()->create(['company_id' => $company->id]);

    Sanctum::actingAs($user, ['*']);
    $this->withHeaders(['company' => $company->id]);
    $policy = new ExpenseCategoryPolicy();

    expect($policy->create($user))->toBeFalse()
        ->and($policy->update($user, $category))->toBeFalse()
        ->and($policy->delete($user, $category))->toBeFalse()
        ->and($policy->restore($user, $category))->toBeFalse()
        ->and($policy->forceDelete($user, $category))->toBeFalse();
});
