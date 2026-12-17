<?php

use App\Http\Requests\DiskEnvironmentRequest;
use App\Space\EnvironmentManager;

test('legacy spaces block without a root line is replaced', function () {
    $path = tempnam(sys_get_temp_dir(), 'env-test-');
    $legacy = "\n".
        'DO_SPACES_KEY=old-key'."\n".
        'DO_SPACES_SECRET="old-secret"'."\n".
        'DO_SPACES_REGION=old-region'."\n".
        'DO_SPACES_BUCKET=old-bucket'."\n".
        'DO_SPACES_ENDPOINT=old-endpoint'."\n";
    file_put_contents($path, 'APP_NAME=Test'."\n".$legacy);

    putenv('DO_SPACES_KEY=old-key');
    $_ENV['DO_SPACES_KEY'] = 'old-key';
    $_SERVER['DO_SPACES_KEY'] = 'old-key';
    config([
        'filesystems.disks.doSpaces.key' => 'old-key',
        'filesystems.disks.doSpaces.secret' => 'old-secret',
        'filesystems.disks.doSpaces.region' => 'old-region',
        'filesystems.disks.doSpaces.bucket' => 'old-bucket',
        'filesystems.disks.doSpaces.endpoint' => 'old-endpoint',
        'filesystems.disks.doSpaces.root' => 'old-root',
    ]);

    $manager = new EnvironmentManager();
    $envPath = new ReflectionProperty(EnvironmentManager::class, 'envPath');
    $envPath->setAccessible(true);
    $envPath->setValue($manager, $path);

    $request = DiskEnvironmentRequest::create('/', 'POST', [
        'selected_driver' => 'doSpaces',
        'do_spaces_key' => 'new-key',
        'do_spaces_secret' => 'new-secret',
        'do_spaces_region' => 'new-region',
        'do_spaces_bucket' => 'new-bucket',
        'do_spaces_endpoint' => 'new-endpoint',
        'do_spaces_root' => 'new-root',
    ]);

    expect($manager->saveDiskVariables($request))->toHaveKey('success');

    $contents = file_get_contents($path);
    expect($contents)
        ->toContain('DO_SPACES_KEY=new-key')
        ->toContain('DO_SPACES_ROOT=new-root')
        ->not->toContain('old-key')
        ->not->toContain('old-endpoint');

    unlink($path);
    putenv('DO_SPACES_KEY');
    unset($_ENV['DO_SPACES_KEY'], $_SERVER['DO_SPACES_KEY']);
});
