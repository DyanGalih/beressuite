<?php

use App\Http\Requests\MailEnvironmentRequest;
use App\Space\EnvironmentManager;

test('mail save uses sender lines as a needle only when explicitly configured', function () {
    $manager = new EnvironmentManager();
    $getMailData = new ReflectionMethod(EnvironmentManager::class, 'getMailData');
    $getMailData->setAccessible(true);

    $request = MailEnvironmentRequest::create('/', 'POST', [
        'mail_driver' => 'smtp',
        'mail_host' => 'smtp.test',
        'mail_port' => 587,
        'mail_encryption' => 'tls',
        'from_name' => 'New Sender',
        'from_mail' => 'new@test.example',
    ]);

    config([
        'mail.from.address' => 'default@test.example',
        'mail.from.name' => 'Default Sender',
        'mail.from.configured' => false,
    ]);

    $fresh = $getMailData->invoke($manager, $request);
    expect($fresh['old_mail_data'])->not->toContain('MAIL_FROM_ADDRESS');

    config([
        'mail.from.address' => 'old@test.example',
        'mail.from.name' => 'Old Sender',
        'mail.from.configured' => true,
    ]);

    $configured = $getMailData->invoke($manager, $request);
    expect($configured['old_mail_data'])
        ->toContain('MAIL_FROM_ADDRESS=old@test.example')
        ->toContain('MAIL_FROM_NAME="Old Sender"');
});
