<?php

use App\Traits\CachesDetailPayload;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Log;

test('generates isolated detail cache keys per audience, entity, company, and id', function () {
    $invoiceClass = new class () extends Model {
        use CachesDetailPayload;

        protected static function detailCacheEntity(): string
        {
            return 'invoice';
        }
    };

    $paymentClass = new class () extends Model {
        use CachesDetailPayload;

        protected static function detailCacheEntity(): string
        {
            return 'payment';
        }
    };

    $keys = [
        $invoiceClass::detailCacheKey('admin', 1, 42),
        $invoiceClass::detailCacheKey('customer', 1, 42),
        $paymentClass::detailCacheKey('admin', 1, 42),
        $paymentClass::detailCacheKey('customer', 1, 42),
        $invoiceClass::detailCacheKey('admin', 2, 42),
    ];

    expect($keys)->toBe([
        'detail:admin:invoice:1:42',
        'detail:customer:invoice:1:42',
        'detail:admin:payment:1:42',
        'detail:customer:payment:1:42',
        'detail:admin:invoice:2:42',
    ])->and(array_unique($keys))->toHaveCount(5);
});

test('stores plain array payload with default 900s ttl and falls back on non-array values', function () {
    Config::set('cache.detail_store', null);
    Config::set('cache.detail_ttl', 900);

    $modelClass = new class () extends Model {
        use CachesDetailPayload;

        protected static function detailCacheEntity(): string
        {
            return 'invoice';
        }
    };

    $key = $modelClass::detailCacheKey('admin', 1, 10);
    Cache::forget($key);

    $calls = 0;
    $first = $modelClass::rememberDetailPayload('admin', 1, 10, function () use (&$calls): array {
        $calls++;

        return ['id' => 10, 'total' => 500];
    });

    $second = $modelClass::rememberDetailPayload('admin', 1, 10, function () use (&$calls): array {
        $calls++;

        return ['id' => 10, 'total' => 999];
    });

    expect($calls)->toBe(1)
        ->and($first)->toBe(['id' => 10, 'total' => 500])
        ->and($second)->toBe(['id' => 10, 'total' => 500])
        ->and(Cache::get($key))->toBe([
            'generation' => null,
            'payload' => ['id' => 10, 'total' => 500],
        ]);

    // Corrupted non-array cached payload triggers fresh resolver recomputation.
    Cache::put($key, 'O:8:"stdClass":0:{}', 900);

    $recomputed = $modelClass::rememberDetailPayload('admin', 1, 10, function () use (&$calls): array {
        $calls++;

        return ['id' => 10, 'total' => 750];
    });

    expect($calls)->toBe(2)
        ->and($recomputed)->toBe(['id' => 10, 'total' => 750])
        ->and(Cache::get($key))->toBe([
            'generation' => null,
            'payload' => ['id' => 10, 'total' => 750],
        ]);

    $modelClass::flushDetailCacheFor(1, 10);
    expect(Cache::get($key))->toBeNull();
});

test('uses configured detail_store and ttl when storing payload', function () {
    Config::set('cache.detail_store', 'redis');
    Config::set('cache.detail_ttl', 900);

    $modelClass = new class () extends Model {
        use CachesDetailPayload;

        protected static function detailCacheEntity(): string
        {
            return 'payment';
        }
    };

    $mockStore = Mockery::mock(CacheRepository::class);
    $mockStore->shouldReceive('get')
        ->once()
        ->with('detail:admin:payment:3:7')
        ->andReturn(null);
    $mockStore->shouldReceive('get')
        ->twice()
        ->with('detailgen:payment:3:7')
        ->andReturn(null);
    $mockStore->shouldReceive('put')
        ->once()
        ->with('detail:admin:payment:3:7', [
            'generation' => null,
            'payload' => ['id' => 7, 'amount' => 1200],
        ], 900)
        ->andReturnTrue();

    Cache::shouldReceive('store')
        ->with('redis')
        ->andReturn($mockStore);

    $payload = $modelClass::rememberDetailPayload('admin', 3, 7, fn (): array => ['id' => 7, 'amount' => 1200]);

    expect($payload)->toBe(['id' => 7, 'amount' => 1200]);
});

test('rejects a payload stamped with an older generation', function () {
    Config::set('cache.detail_store', null);

    $modelClass = new class () extends Model {
        use CachesDetailPayload;

        protected static function detailCacheEntity(): string
        {
            return 'invoice';
        }
    };

    Cache::put($modelClass::detailGenerationKey(1, 10), 'current-generation', 3600);
    Cache::put($modelClass::detailCacheKey('admin', 1, 10), [
        'generation' => 'old-generation',
        'payload' => ['id' => 10, 'total' => 100],
    ], 900);

    $result = $modelClass::rememberDetailPayload(
        'admin',
        1,
        10,
        fn (): array => ['id' => 10, 'total' => 200]
    );

    expect($result)->toBe(['id' => 10, 'total' => 200])
        ->and(Cache::get($modelClass::detailCacheKey('admin', 1, 10)))->toBe([
            'generation' => 'current-generation',
            'payload' => ['id' => 10, 'total' => 200],
        ]);
});

test('uses a fresh generation token for every flush', function () {
    Config::set('cache.detail_store', 'redis');
    Config::set('cache.detail_ttl', 900);

    $modelClass = new class () extends Model {
        use CachesDetailPayload;

        protected static function detailCacheEntity(): string
        {
            return 'payment';
        }
    };

    $store = Mockery::mock(CacheRepository::class);
    $tokens = [];
    $store->shouldReceive('put')
        ->twice()
        ->withArgs(function (string $key, mixed $value, int $ttl) use (&$tokens): bool {
            if (! str_starts_with($key, 'detailgen:payment:1:10')) {
                return false;
            }

            $tokens[] = $value;

            return is_string($value) && preg_match('/\A[0-9a-f]{32}\z/', $value) === 1 && $ttl === 3600;
        })
        ->andReturnTrue();
    $store->shouldReceive('forget')->times(4)->andReturnTrue();

    Cache::shouldReceive('store')
        ->with('redis')
        ->andReturn($store);

    $modelClass::flushDetailCacheFor(1, 10);
    $modelClass::flushDetailCacheFor(1, 10);

    expect($tokens)->toHaveCount(2)
        ->and($tokens[0])->not->toBe($tokens[1]);
});

test('fails open on cache exceptions and logs only safe structural metadata', function () {
    Config::set('cache.detail_store', 'redis');

    $modelClass = new class () extends Model {
        use CachesDetailPayload;

        protected static function detailCacheEntity(): string
        {
            return 'invoice';
        }
    };

    Cache::shouldReceive('store')
        ->with('redis')
        ->andThrow(new RuntimeException('Connection refused tcp://:super-secret-redis-pass@10.0.0.5:6379 payload={"customer":"Acme"}'));

    $logged = [];
    Log::shouldReceive('warning')
        ->once()
        ->withArgs(function (string $message, array $context) use (&$logged): bool {
            $logged = ['message' => $message, 'context' => $context];

            return true;
        });

    $result = $modelClass::rememberDetailPayload('admin', 1, 99, fn (): array => ['id' => 99, 'total' => 2500]);

    expect($result)->toBe(['id' => 99, 'total' => 2500])
        ->and($logged['context'])->toBe([
            'operation' => 'read',
            'entity' => 'invoice',
            'audience' => 'admin',
            'company_id' => 1,
            'id' => 99,
            'exception_class' => RuntimeException::class,
        ]);

    $serializedLog = json_encode($logged);
    expect($serializedLog)
        ->not->toContain('super-secret-redis-pass')
        ->not->toContain('10.0.0.5')
        ->not->toContain('Acme')
        ->not->toContain('2500');
});
