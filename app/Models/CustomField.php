<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class CustomField extends Model
{
    use HasFactory;

    protected $guarded = [
        'id',
    ];

    protected $appends = [
        'defaultAnswer',
    ];

    protected function casts(): array
    {
        return [
            'date_answer' => 'datetime',
            'date_time_answer' => 'datetime',
            'options' => 'array',
        ];
    }

    public function setTimeAnswerAttribute($value)
    {
        if ($value && $value != null) {
            $this->attributes['time_answer'] = date("H:i:s", strtotime($value));
        }
    }

    public function setOptionsAttribute($value)
    {
        $this->attributes['options'] = json_encode($value);
    }

    public function getDefaultAnswerAttribute()
    {
        $value_type = getCustomFieldValueKey($this->type);

        return $this->$value_type;
    }

    public function getInUseAttribute(): bool
    {
        return $this->customFieldValues()->exists();
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function customFieldValues(): HasMany
    {
        return $this->hasMany(CustomFieldValue::class);
    }

    public function scopeWhereCompany($query, int|string $company)
    {
        return $query->where('custom_fields.company_id', $company);
    }

    public function scopeWhereSearch($query, $search)
    {
        $query->where(function ($query) use ($search) {
            $query->where('label', 'LIKE', '%'.$search.'%')
                ->orWhere('name', 'LIKE', '%'.$search.'%');
        });
    }

    public function scopePaginateData($query, $limit)
    {
        $limit = $limit === 'all' ? 100 : filter_var($limit, FILTER_VALIDATE_INT);
        $limit = $limit !== false && $limit > 0 ? min($limit, 100) : 10;

        return $query->paginate($limit);
    }

    public function scopeApplyFilters($query, array $filters)
    {
        $filters = collect($filters);

        if ($filters->get('type')) {
            $query->whereType($filters->get('type'));
        }

        if ($filters->get('search')) {
            $query->whereSearch($filters->get('search'));
        }
    }

    public function scopeWhereType($query, $type)
    {
        $query->where('custom_fields.model_type', $type);
    }

    /**
     * @return array<int, array{entity: string, company_id: int|string, id: int|string}>
     */
    public function detailCacheTargets(): array
    {
        if ($this->company_id === null) {
            return [];
        }

        $targets = [];
        $grouped = $this->customFieldValues()
            ->where('company_id', $this->company_id)
            ->get(['custom_field_valuable_type', 'custom_field_valuable_id'])
            ->groupBy('custom_field_valuable_type');

        $invoiceIds = $grouped->get(Invoice::class, collect())->pluck('custom_field_valuable_id')->all();

        $invoiceItemIds = $grouped->get(InvoiceItem::class, collect())->pluck('custom_field_valuable_id')->all();
        if ($invoiceItemIds !== []) {
            $invoiceIds = array_merge(
                $invoiceIds,
                InvoiceItem::where('company_id', $this->company_id)
                    ->whereIn('id', $invoiceItemIds)
                    ->pluck('invoice_id')
                    ->all()
            );
        }

        $itemIds = $grouped->get(Item::class, collect())->pluck('custom_field_valuable_id')->all();
        if ($itemIds !== []) {
            $invoiceIds = array_merge(
                $invoiceIds,
                InvoiceItem::where('company_id', $this->company_id)
                    ->whereIn('item_id', $itemIds)
                    ->pluck('invoice_id')
                    ->all()
            );
        }

        $customerIds = $grouped->get(Customer::class, collect())->pluck('custom_field_valuable_id')->all();
        if ($customerIds !== []) {
            $invoiceIds = array_merge(
                $invoiceIds,
                Invoice::whereCompany($this->company_id)
                    ->whereIn('customer_id', $customerIds)
                    ->pluck('id')
                    ->all()
            );

            foreach (Payment::whereCompany($this->company_id)->whereIn('customer_id', $customerIds)->pluck('id') as $paymentId) {
                $targets[] = [
                    'entity' => 'payment',
                    'company_id' => $this->company_id,
                    'id' => $paymentId,
                ];
            }
        }

        $invoiceIds = array_values(array_unique(array_filter($invoiceIds)));
        if ($invoiceIds !== []) {
            $targets = array_merge(
                $targets,
                Invoice::detailCacheTargetsForInvoices(
                    Invoice::whereCompany($this->company_id)->whereIn('id', $invoiceIds)->get(['id', 'company_id'])
                )
            );
        }

        foreach ($grouped->get(Payment::class, collect())->pluck('custom_field_valuable_id') as $paymentId) {
            $targets[] = [
                'entity' => 'payment',
                'company_id' => $this->company_id,
                'id' => $paymentId,
            ];
        }

        return $targets;
    }
}
