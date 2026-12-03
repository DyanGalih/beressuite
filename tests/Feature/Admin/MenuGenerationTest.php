<?php

use App\Models\User;
use App\Traits\GeneratesMenuTrait;

test('GeneratesMenuTrait builds main_menu and setting_menu directly from crater config', function () {
    $generator = new class () {
        use GeneratesMenuTrait;
    };

    $owner = new class () extends User {
        public function isOwner(): bool
        {
            return true;
        }
    };

    $superAdmin = new class () extends User {
        public function isOwner(): bool
        {
            return true;
        }

        public function isSuperAdmin(): bool
        {
            return true;
        }
    };

    $mainMenu = $generator->generateMenu('main_menu', $owner);
    $ownerMenu = $generator->generateMenu('setting_menu', $owner);
    $superAdminMenu = $generator->generateMenu('setting_menu', $superAdmin);

    $superAdminOnly = collect(config('crater.setting_menu'))->where('super_admin_only', true)->count();

    expect($mainMenu)->toHaveCount(count(config('crater.main_menu')))
        ->and($mainMenu[0])->toHaveKeys(['title', 'link', 'icon', 'name', 'group'])
        ->and($ownerMenu)->toHaveCount(count(config('crater.setting_menu')) - $superAdminOnly)
        ->and($superAdminMenu)->toHaveCount(count(config('crater.setting_menu')))
        ->and($superAdminMenu[0])->toHaveKeys(['title', 'link', 'icon', 'name', 'group']);
});

test('User::checkAccess enforces owner_only and ability checks on menu config arrays', function () {
    $restrictedUser = new class () extends User {
        public function isOwner(): bool
        {
            return false;
        }

        public function can($abilities, $arguments = []): bool
        {
            return $abilities === 'view-invoice' && $arguments === \App\Models\Invoice::class;
        }
    };

    expect($restrictedUser->checkAccess([
        'owner_only' => false,
        'ability' => '',
        'model' => '',
    ]))->toBeTrue();

    expect($restrictedUser->checkAccess([
        'owner_only' => true,
        'ability' => '',
        'model' => '',
    ]))->toBeFalse();

    expect($restrictedUser->checkAccess([
        'owner_only' => false,
        'ability' => 'view-invoice',
        'model' => \App\Models\Invoice::class,
    ]))->toBeTrue();

    expect($restrictedUser->checkAccess([
        'owner_only' => false,
        'ability' => 'delete-invoice',
        'model' => \App\Models\Invoice::class,
    ]))->toBeFalse();

    expect($restrictedUser->checkAccess([
        'owner_only' => false,
        'super_admin_only' => true,
        'ability' => '',
        'model' => '',
    ]))->toBeFalse();

    $superAdmin = new class () extends User {
        public function isSuperAdmin(): bool
        {
            return true;
        }
    };

    expect($superAdmin->checkAccess([
        'owner_only' => true,
        'super_admin_only' => true,
        'ability' => '',
        'model' => '',
    ]))->toBeTrue();
});
