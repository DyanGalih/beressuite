<?php

use App\Models\Company;
use App\Models\User;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Broadcast;
use Laravel\Sanctum\Sanctum;

beforeEach(function () {
    Artisan::call('db:seed', ['--class' => 'DatabaseSeeder', '--force' => true]);
    Artisan::call('db:seed', ['--class' => 'DemoSeeder', '--force' => true]);
});

test('unauthenticated request to broadcasting auth is rejected with 401', function () {
    $response = $this->postJson('/broadcasting/auth', [
        'channel_name' => 'private-user.1',
        'socket_id' => '1234.5678',
    ]);

    $response->assertStatus(401);
});

test('authenticated request to broadcasting auth allows authorized company channel', function () {
    $user = User::find(1);
    $companyId = $user->companies()->first()->id;
    Sanctum::actingAs($user, ['*']);

    $response = $this->postJson('/broadcasting/auth', [
        'channel_name' => "private-company.{$companyId}",
        'socket_id' => '1234.5678',
    ]);

    $response->assertSuccessful();
});

test('broadcast channel callbacks reject foreign user and company channels', function () {
    $user = User::find(1);
    $foreignCompany = Company::factory()->create(['owner_id' => User::factory()->create()->id]);
    $foreignUser = User::factory()->create();

    $channels = Broadcast::getChannels();

    expect($channels->get('user.{uid}')($user, $foreignUser->id))->toBeFalse()
        ->and($channels->get('company.{companyId}')($user, $foreignCompany->id))->toBeFalse();
});

test('broadcast conversation callback rejects unsupported channels', function () {
    $callback = Broadcast::getChannels()->get('conversation.{cid}');

    expect($callback(User::find(1), 1))->toBeFalse();
});
