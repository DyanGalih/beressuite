<?php

namespace App\Models;

use App\Traits\FinancialAuditable;
use App\Traits\HasCustomFieldsTrait;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use OwenIt\Auditing\Auditable;
use OwenIt\Auditing\Contracts\Auditable as AuditableContract;
use Spatie\MediaLibrary\HasMedia;
use Spatie\MediaLibrary\InteractsWithMedia;

class Expense extends Model implements HasMedia, AuditableContract
{
    use HasFactory;
    use InteractsWithMedia;
    use Auditable;
    use FinancialAuditable;
    use HasCustomFieldsTrait;

    protected $guarded = ['id'];

    protected $appends = [
        'formattedExpenseDate',
        'formattedCreatedAt',
        'receipt',
        'receiptMeta',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'expense_date' => 'datetime:Y-m-d',
            'notes' => 'string',
            'exchange_rate' => 'float',
        ];
    }

    public function transformAudit(array $data): array
    {
        return $this->financialTransformAudit($data);
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(ExpenseCategory::class, 'expense_category_id');
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class, 'customer_id');
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class, 'company_id');
    }

    public function paymentMethod(): BelongsTo
    {
        return $this->belongsTo(PaymentMethod::class);
    }

    public function currency(): BelongsTo
    {
        return $this->belongsTo(Currency::class, 'currency_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'creator_id');
    }

    public function getFormattedExpenseDateAttribute($value): ?string
    {
        if (! $this->expense_date) {
            return null;
        }

        $dateFormat = CompanySetting::getSetting('carbon_date_format', $this->company_id);

        return Carbon::parse($this->expense_date)->format($dateFormat);
    }

    public function getFormattedCreatedAtAttribute($value): ?string
    {
        if (! $this->created_at) {
            return null;
        }

        $dateFormat = CompanySetting::getSetting('carbon_date_format', $this->company_id);

        return Carbon::parse($this->created_at)->format($dateFormat);
    }

    public function getReceiptUrlAttribute($value): ?array
    {
        $media = $this->getFirstMedia('receipts');

        if ($media) {
            return [
                'url' => $media->getFullUrl(),
                'type' => $media->type,
            ];
        }

        return null;
    }

    public function getReceiptAttribute($value): ?string
    {
        $media = $this->getFirstMedia('receipts');

        if ($media) {
            return $media->getPath();
        }

        return null;
    }

    public function getReceiptMetaAttribute($value): mixed
    {
        $media = $this->getFirstMedia('receipts');

        if ($media) {
            return $media;
        }

        return null;
    }

    public function scopeExpensesBetween(Builder $query, $start, $end): Builder
    {
        return $query->whereBetween(
            'expenses.expense_date',
            [$start->format('Y-m-d'), $end->format('Y-m-d')]
        );
    }

    public function scopeWhereCategoryName(Builder $query, $search): Builder
    {
        foreach (explode(' ', $search) as $term) {
            $query->whereHas('category', function ($subQuery) use ($term) {
                $subQuery->where('name', 'LIKE', '%'.$term.'%');
            });
        }

        return $query;
    }

    public function scopeWhereNotes(Builder $query, $search): Builder
    {
        return $query->where('notes', 'LIKE', '%'.$search.'%');
    }

    public function scopeWhereCategory(Builder $query, $categoryId): Builder
    {
        return $query->where('expenses.expense_category_id', $categoryId);
    }

    public function scopeWhereUser(Builder $query, $customer_id): Builder
    {
        return $query->where('expenses.customer_id', $customer_id);
    }

    public function scopeWhereCustomer(Builder $query, int|string $customer_id): Builder
    {
        return $query->whereUser($customer_id);
    }

    public function scopeApplyFilters(Builder $query, array $filters): void
    {
        $filters = collect($filters);

        if ($filters->get('expense_category_id')) {
            $query->whereCategory($filters->get('expense_category_id'));
        }

        if ($filters->get('customer_id')) {
            $query->whereUser($filters->get('customer_id'));
        }

        if ($filters->get('expense_id')) {
            $query->whereExpense($filters->get('expense_id'));
        }

        if ($filters->get('from_date') && $filters->get('to_date')) {
            $start = Carbon::createFromFormat('Y-m-d', $filters->get('from_date'));
            $end = Carbon::createFromFormat('Y-m-d', $filters->get('to_date'));
            $query->expensesBetween($start, $end);
        }

        if ($filters->get('orderByField') || $filters->get('orderBy')) {
            $field = $filters->get('orderByField') ? $filters->get('orderByField') : 'expense_date';
            $orderBy = $filters->get('orderBy') ? $filters->get('orderBy') : 'asc';
            $query->whereOrder($field, $orderBy);
        }

        if ($filters->get('search')) {
            $query->whereSearch($filters->get('search'));
        }
    }

    public function scopeWhereExpense(Builder $query, $expense_id): Builder
    {
        return $query->where('expenses.id', $expense_id);
    }

    public function scopeWhereSearch(Builder $query, $search): Builder
    {
        foreach (explode(' ', $search) as $term) {
            $query->where(function ($subQuery) use ($term) {
                $subQuery->whereHas('category', function ($categoryQuery) use ($term) {
                    $categoryQuery->where('name', 'LIKE', '%'.$term.'%');
                })
                ->orWhere('expenses.notes', 'LIKE', '%'.$term.'%');
            });
        }

        return $query;
    }

    public function scopeWhereOrder(Builder $query, $orderByField, $orderBy): Builder
    {
        return $query->orderBy($orderByField, $orderBy);
    }

    public function scopeWhereCompany(Builder $query, int|string $company): Builder
    {
        return $query->where('expenses.company_id', $company);
    }

    public function scopeWhereCompanyId(Builder $query, $company): Builder
    {
        return $query->where('expenses.company_id', $company);
    }

    public function scopePaginateData(Builder $query, int|string|null $limit = null): mixed
    {
        if ($limit == 'all') {
            return $query->get();
        }

        return $query->paginate($limit);
    }

    public function scopeExpensesAttributes(Builder $query): Builder
    {
        return $query->select(
            DB::raw('
                count(*) as expenses_count,
                sum(base_amount) as total_amount,
                expense_category_id')
        )
            ->groupBy('expense_category_id');
    }
}
