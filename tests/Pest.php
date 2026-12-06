<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

$appKey = 'base64:'.base64_encode(random_bytes(32));
putenv("APP_KEY={$appKey}");
$_ENV['APP_KEY'] = $_SERVER['APP_KEY'] = $appKey;

uses(TestCase::class, RefreshDatabase::class)->in('Feature');
uses(TestCase::class, RefreshDatabase::class)->in('Unit');
