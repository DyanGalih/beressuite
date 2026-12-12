<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class ExchangeRateProvider extends Model
{
    use HasFactory;

    protected $guarded = [
        'id',
    ];

    protected function casts(): array
    {
        return [
            'currencies' => 'array',
            'driver_config' => 'array',
            'active' => 'boolean',
        ];
    }

    public function company(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function setCurrenciesAttribute($value)
    {
        $this->attributes['currencies'] = json_encode($value);
    }

    public function setDriverConfigAttribute($value)
    {
        $this->attributes['driver_config'] = json_encode($value);
    }

    public function scopeWhereCompany($query, int|string $company)
    {
        return $query->where('exchange_rate_providers.company_id', $company);
    }

    public static function createFromPayload(array $payload): self
    {
        $exchangeRateProvider = self::create($payload);

        return $exchangeRateProvider;
    }

    public function updateFromPayload(array $payload): self
    {
        $this->update($payload);

        return $this;
    }

    public static function checkActiveCurrencies(iterable $currencies, int|string $companyId)
    {
        $query = ExchangeRateProvider::whereJsonContains('currencies', $currencies)
            ->whereCompany($companyId)
            ->where('active', true)
            ->get();

        return $query;
    }

    public function checkUpdateActiveCurrencies(
        iterable $currencies,
        bool $active,
        int|string $companyId
    ) {
        $query = ExchangeRateProvider::where('active', $active)
            ->whereCompany($companyId)
            ->where('id', '<>', $this->id)
            ->whereJsonContains('currencies', $currencies)
            ->get();

        return $query;
    }
}
