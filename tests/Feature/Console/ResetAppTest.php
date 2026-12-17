<?php

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Artisan;

test('reset app refuses to run outside local and testing environments', function () {
    app()->detectEnvironment(fn () => 'production');

    $exitCode = Artisan::call('reset:app', ['--force' => true]);

    expect($exitCode)->toBe(Command::FAILURE)
        ->and(Artisan::output())->toContain('only available in local and testing environments')
        ->and(Artisan::output())->not->toContain('Running migrate:fresh');
});

test('reset app refuses to run locally without seed credentials', function () {
    app()->detectEnvironment(fn () => 'local');

    config([
        'services.seed_admin.email' => null,
        'services.seed_admin.password' => null,
    ]);

    $exitCode = Artisan::call('reset:app', ['--force' => true]);

    expect($exitCode)->toBe(Command::FAILURE)
        ->and(Artisan::output())->toContain('SEED_ADMIN_EMAIL and SEED_ADMIN_PASSWORD')
        ->and(Artisan::output())->not->toContain('Running migrate:fresh');
});
