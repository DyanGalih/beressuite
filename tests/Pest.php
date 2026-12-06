<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

putenv('APP_KEY=base64:'.base64_encode(random_bytes(32)));

uses(TestCase::class, RefreshDatabase::class)->in('Feature');
uses(TestCase::class, RefreshDatabase::class)->in('Unit');
