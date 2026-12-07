<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Unit extends Model
{
    use HasFactory;

    protected $fillable = ['name', 'company_id'];

    public function items(): HasMany
    {
        return $this->hasMany(Item::class);
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function scopeWhereCompany(Builder $query, int|string $company): Builder
    {
        return $query->where('company_id', $company);
    }

    public function scopeWhereUnit(Builder $query, int|string $unit_id): Builder
    {
        return $query->where('id', $unit_id);
    }

    public function scopeWhereSearch(Builder $query, string $search): Builder
    {
        return $query->where('name', 'LIKE', '%'.$search.'%');
    }

    public function scopeApplyFilters(Builder $query, array $filters): Builder
    {
        $filters = collect($filters);

        if ($filters->get('search')) {
            $query->whereSearch($filters->get('search'));
        }

        if ($filters->get('unit_id')) {
            $query->whereUnit($filters->get('unit_id'));
        }

        if ($filters->get('company_id')) {
            $query->whereCompany($filters->get('company_id'));
        }

        return $query;
    }

    public function scopePaginateData(Builder $query, int|string $limit): mixed
    {
        $limit = $limit === 'all' ? 100 : filter_var($limit, FILTER_VALIDATE_INT);
        $limit = $limit !== false && $limit > 0 ? min($limit, 100) : 10;

        return $query->paginate($limit);
    }
}
