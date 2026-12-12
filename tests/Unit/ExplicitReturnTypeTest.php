<?php

use App\Models\Country;
use App\Models\ExchangeRateLog;
use App\Models\ExchangeRateProvider;
use App\Models\Note;
use App\Models\Transaction;
use App\Models\UserSetting;
use Illuminate\Support\Facades\File;

function classFromPhpFile(string $path): ?string
{
    $source = file_get_contents($path);

    if (! preg_match('/^namespace\s+([^;]+);/m', $source, $ns)) {
        return null;
    }

    if (! preg_match('/^(?:final\s+|abstract\s+)?class\s+([A-Za-z0-9_]+)/m', $source, $class)) {
        return null;
    }

    return $ns[1].'\\'.$class[1];
}

test('http resources declare an array return type', function () {
    foreach (File::allFiles(app_path('Http/Resources')) as $file) {
        $class = classFromPhpFile($file->getPathname());
        if ($class === null || ! class_exists($class)) {
            continue;
        }

        $method = new ReflectionMethod($class, 'toArray');

        expect($method->hasReturnType())->toBeTrue("{$class}::toArray must declare a return type")
            ->and((string) $method->getReturnType())->toBe('array', "{$class}::toArray must return array");
    }
});

test('authorization policies declare bool decisions', function () {
    $skip = ['restore', 'forceDelete'];

    foreach (File::allFiles(app_path('Policies')) as $file) {
        $class = classFromPhpFile($file->getPathname());
        if ($class === null || ! class_exists($class)) {
            continue;
        }

        $reflection = new ReflectionClass($class);
        $classFile = $reflection->getFileName();
        foreach ($reflection->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
            if ($method->isConstructor() || $method->getFileName() !== $classFile || in_array($method->getName(), $skip, true)) {
                continue;
            }

            expect($method->hasReturnType())->toBeTrue("{$class}::{$method->getName()} must declare a return type")
                ->and((string) $method->getReturnType())->toBe('bool', "{$class}::{$method->getName()} must return bool");
        }
    }
});

test('controller actions declare explicit return types', function () {
    foreach (File::allFiles(app_path('Http/Controllers/V1')) as $file) {
        $class = classFromPhpFile($file->getPathname());
        if ($class === null || ! class_exists($class)) {
            continue;
        }

        $reflection = new ReflectionClass($class);
        $classFile = $reflection->getFileName();
        foreach ($reflection->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
            if ($method->isConstructor() || $method->getFileName() !== $classFile) {
                continue;
            }

            expect($method->hasReturnType())->toBeTrue("{$class}::{$method->getName()} must declare a return type");
        }
    }
});

test('model relation methods declare relation return types', function () {
    $relations = [
        [ExchangeRateProvider::class, 'company'],
        [Country::class, 'address'],
        [ExchangeRateLog::class, 'currency'],
        [ExchangeRateLog::class, 'company'],
        [Transaction::class, 'payments'],
        [Transaction::class, 'invoice'],
        [Transaction::class, 'company'],
        [UserSetting::class, 'user'],
        [Note::class, 'company'],
    ];

    foreach ($relations as [$class, $method]) {
        $reflection = new ReflectionMethod($class, $method);

        expect($reflection->hasReturnType())->toBeTrue("{$class}::{$method} must declare a relation return type");
    }
});
