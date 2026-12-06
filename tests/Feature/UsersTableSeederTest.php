<?php

use App\Models\User;
use Database\Seeders\UsersTableSeeder;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Hash;

beforeEach(function () {
    Artisan::call('db:seed', ['--class' => 'DatabaseSeeder', '--force' => true]);
});

test('users table seeder leaves existing user password unchanged', function () {
    $customPassword = 'CustomSecurePassword!456';

    $user = User::where('email', 'test@example.test')->first();
    expect($user)->not->toBeNull();

    $user->update([
        'password' => $customPassword,
    ]);

    expect(Hash::check($customPassword, $user->fresh()->password))->toBeTrue();

    // Run the seeder
    $seeder = new UsersTableSeeder();
    $seeder->run();

    $user->refresh();
    expect(Hash::check($customPassword, $user->password))->toBeTrue();
});


test('users table seeder skips non-local environments', function () {
    $count = User::count();
    app()->instance('env', 'production');
    config([
        'services.seed_admin.email' => 'admin@example.test',
        'services.seed_admin.password' => 'SeedAdminPassword!789',
    ]);

    (new UsersTableSeeder())->run();

    expect(User::count())->toBe($count);
});
