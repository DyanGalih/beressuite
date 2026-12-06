<?php

namespace App\Traits;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;
use WeakMap;

trait CachesDetailPayload
{
    /**
     * @var WeakMap<Model, array<int, array{entity: string, company_id: int|string, id: int|string}>>|null
     */
    private static ?WeakMap $pendingDeleteCacheTargets = null;

    abstract protected static function detailCacheEntity(): string;

    protected static function bootCachesDetailPayload(): void
    {
        static::saved(function (Model $model): void {
            $model->scheduleDetailCacheFlush();
        });

        static::deleting(function (Model $model): void {
            static::$pendingDeleteCacheTargets ??= new WeakMap();
            static::$pendingDeleteCacheTargets[$model] = $model->detailCacheTargets();
        });

        static::deleted(function (Model $model): void {
            $targets = static::$pendingDeleteCacheTargets[$model] ?? $model->detailCacheTargets();
            if (static::$pendingDeleteCacheTargets !== null) {
                unset(static::$pendingDeleteCacheTargets[$model]);
            }

            static::flushDetailCacheTargetsAfterCommit($targets);
        });
    }

    public static function detailCacheKey(string $audience, int|string $companyId, int|string $id, ?string $entity = null): string
    {
        return sprintf(
            'detail:%s:%s:%s:%s',
            $audience,
            $entity ?? static::detailCacheEntity(),
            $companyId,
            $id
        );
    }

    public static function detailGenerationKey(int|string $companyId, int|string $id, ?string $entity = null): string
    {
        return sprintf(
            'detailgen:%s:%s:%s',
            $entity ?? static::detailCacheEntity(),
            $companyId,
            $id
        );
    }

    /**
     * @param callable(): array<string, mixed> $resolver
     * @return array<string, mixed>
     */
    public static function rememberDetailPayload(
        string $audience,
        int|string $companyId,
        int|string $id,
        callable $resolver
    ): array {
        $key = static::detailCacheKey($audience, $companyId, $id);
        $genKey = static::detailGenerationKey($companyId, $id);
        $storeName = static::detailCacheStoreName();
        $ttl = static::detailCacheTtl();

        try {
            $store = Cache::store($storeName);
            $generation = $store->get($genKey);
            $cached = $store->get($key);

            if (
                is_array($cached)
                && array_key_exists('generation', $cached)
                && array_key_exists('payload', $cached)
                && $cached['generation'] === $generation
                && is_array($cached['payload'])
            ) {
                return $cached['payload'];
            }
        } catch (Throwable $e) {
            static::logDetailCacheWarning('read', $audience, $companyId, $id, $e);

            return $resolver();
        }

        $payload = $resolver();

        try {
            // Stamp payloads so a late writer remains unreadable after a generation bump.
            if ($store->get($genKey) !== $generation) {
                return $payload;
            }

            $store->put($key, ['generation' => $generation, 'payload' => $payload], $ttl);
        } catch (Throwable $e) {
            static::logDetailCacheWarning('write', $audience, $companyId, $id, $e);
        }

        return $payload;
    }

    public static function flushDetailCacheFor(int|string $companyId, int|string $id, ?string $entity = null): void
    {
        $targetEntity = $entity ?? static::detailCacheEntity();
        $storeName = static::detailCacheStoreName();

        // Bump before forgetting so in-flight rememberDetailPayload() writers
        // observe a changed generation and skip republishing a stale payload.
        try {
            $store = Cache::store($storeName);
            $genKey = static::detailGenerationKey($companyId, $id, $targetEntity);
            $store->put($genKey, bin2hex(random_bytes(16)), static::detailCacheTtl() * 4);
        } catch (Throwable $e) {
            static::logDetailCacheWarning('flush_generation', 'both', $companyId, $id, $e, $targetEntity);
        }

        foreach (['admin', 'customer'] as $audience) {
            $key = static::detailCacheKey($audience, $companyId, $id, $targetEntity);

            try {
                Cache::store($storeName)->forget($key);
            } catch (Throwable $e) {
                static::logDetailCacheWarning('flush', $audience, $companyId, $id, $e, $targetEntity);
            }
        }
    }

    /**
     * @param array<int, array{entity: string, company_id: int|string, id: int|string}> $targets
     */
    public static function flushDetailCacheTargetsAfterCommit(array $targets): void
    {
        if ($targets === []) {
            return;
        }

        $uniqueTargets = [];
        foreach ($targets as $target) {
            $dedupeKey = $target['entity'].':'.$target['company_id'].':'.$target['id'];
            $uniqueTargets[$dedupeKey] = $target;
        }

        DB::afterCommit(static function () use ($uniqueTargets): void {
            foreach ($uniqueTargets as $target) {
                static::flushDetailCacheFor($target['company_id'], $target['id'], $target['entity']);
            }
        });
    }

    public function flushDetailCacheAfterCommit(): void
    {
        $this->scheduleDetailCacheFlush();
    }

    protected function scheduleDetailCacheFlush(): void
    {
        static::flushDetailCacheTargetsAfterCommit($this->detailCacheTargets());
    }

    /**
     * @return array<int, array{entity: string, company_id: int|string, id: int|string}>
     */
    protected function detailCacheTargets(): array
    {
        if ($this->company_id === null || $this->getKey() === null) {
            return [];
        }

        return [
            [
                'entity' => static::detailCacheEntity(),
                'company_id' => $this->company_id,
                'id' => $this->getKey(),
            ],
        ];
    }

    protected static function detailCacheStoreName(): string
    {
        $configured = config('cache.detail_store');

        return is_string($configured) && $configured !== ''
            ? $configured
            : (string) config('cache.default');
    }

    protected static function detailCacheTtl(): int
    {
        $ttl = (int) config('cache.detail_ttl', 900);

        return $ttl > 0 ? $ttl : 900;
    }

    protected static function logDetailCacheWarning(
        string $operation,
        string $audience,
        int|string $companyId,
        int|string $id,
        Throwable $exception,
        ?string $entity = null
    ): void {
        Log::warning('Detail cache operation failed; falling back.', [
            'operation' => $operation,
            'entity' => $entity ?? static::detailCacheEntity(),
            'audience' => $audience,
            'company_id' => $companyId,
            'id' => $id,
            'exception_class' => $exception::class,
        ]);
    }
}
