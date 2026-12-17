<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class PaymentMethod extends Model
{
    use HasFactory;

    protected $guarded = [
        'id',
    ];

    public const TYPE_GENERAL = 'GENERAL';
    public const TYPE_MODULE = 'MODULE';

    protected static function booted(): void
    {
        static::saved(function (self $paymentMethod): void {
            if ($paymentMethod->company_id === null) {
                return;
            }

            $targets = Payment::whereCompany($paymentMethod->company_id)
                ->where('payment_method_id', $paymentMethod->id)
                ->pluck('id')
                ->map(static fn (int|string $paymentId): array => [
                    'entity' => 'payment',
                    'company_id' => $paymentMethod->company_id,
                    'id' => $paymentId,
                ])
                ->all();

            Payment::flushDetailCacheTargetsAfterCommit($targets);
        });
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'settings' => 'array',
            'use_test_env' => 'boolean',
        ];
    }

    public function setSettingsAttribute($value): void
    {
        $this->attributes['settings'] = json_encode($value);
    }

    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class);
    }

    public function expenses(): HasMany
    {
        return $this->hasMany(Expense::class);
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function scopeWhereCompanyId(Builder $query, $id): Builder
    {
        return $query->where('company_id', $id);
    }

    public function scopeWhereCompany(Builder $query, int|string $company): Builder
    {
        return $query->where('company_id', $company);
    }

    public function scopeWherePaymentMethod(Builder $query, $payment_id): Builder
    {
        return $query->where('id', $payment_id);
    }

    public function scopeWhereSearch(Builder $query, $search): Builder
    {
        return $query->where('name', 'LIKE', '%'.$search.'%');
    }

    public function scopeApplyFilters(Builder $query, array $filters): void
    {
        $filters = collect($filters);

        if ($filters->get('method_id')) {
            $query->wherePaymentMethod($filters->get('method_id'));
        }

        if ($filters->get('company_id')) {
            $query->whereCompany($filters->get('company_id'));
        }

        if ($filters->get('search')) {
            $query->whereSearch($filters->get('search'));
        }
    }

    public function scopePaginateData(Builder $query, int|string|null $limit = null): mixed
    {
        $limit = $limit === 'all' ? 100 : filter_var($limit, FILTER_VALIDATE_INT);
        $limit = $limit !== false && $limit > 0 ? min($limit, 100) : 10;

        return $query->paginate($limit);
    }

    public static function getSettings($id): ?array
    {
        return PaymentMethod::find($id)?->settings;
    }
}
