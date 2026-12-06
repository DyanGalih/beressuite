<?php

namespace App\Models;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\DB;

class Tax extends Model
{
    use HasFactory;

    protected $guarded = [
        'id',
    ];

    protected function casts(): array
    {
        return [
            'amount' => 'integer',
            'percent' => 'float',
            'compound_tax' => 'boolean',
        ];
    }

    public static function filterTaxPayload(array $payload): array
    {
        $columnKeys = [
            'tax_type_id',
            'invoice_id',
            'estimate_id',
            'invoice_item_id',
            'estimate_item_id',
            'item_id',
            'company_id',
            'name',
            'amount',
            'percent',
            'compound_tax',
            'exchange_rate',
            'base_amount',
            'currency_id',
            'recurring_invoice_id',
        ];

        return array_intersect_key($payload, array_flip($columnKeys));
    }

    public function taxType(): BelongsTo
    {
        return $this->belongsTo(TaxType::class);
    }

    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class);
    }

    public function recurringInvoice(): BelongsTo
    {
        return $this->belongsTo(RecurringInvoice::class);
    }

    public function estimate(): BelongsTo
    {
        return $this->belongsTo(Estimate::class);
    }

    public function currency(): BelongsTo
    {
        return $this->belongsTo(Currency::class);
    }

    public function invoiceItem(): BelongsTo
    {
        return $this->belongsTo(InvoiceItem::class);
    }

    public function estimateItem(): BelongsTo
    {
        return $this->belongsTo(EstimateItem::class);
    }

    public function item(): BelongsTo
    {
        return $this->belongsTo(Item::class);
    }

    public function scopeWhereCompany(Builder $query, $company_id): Builder
    {
        return $query->where('company_id', $company_id);
    }

    public function scopeTaxAttributes(Builder $query): Builder
    {
        return $query->select(
            DB::raw('sum(base_amount) as total_tax_amount, tax_type_id')
        )->groupBy('tax_type_id');
    }

    public function scopeInvoicesBetween(Builder $query, $start, $end, int|string|null $company = null): Builder
    {
        return $query->where(function (Builder $query) use ($start, $end, $company) {
            $query->whereHas('invoice', function ($subQuery) use ($start, $end, $company) {
                $subQuery->where('paid_status', Invoice::STATUS_PAID)
                    ->when($company !== null, fn ($query) => $query->where('invoices.company_id', $company))
                    ->whereBetween(
                        'invoice_date',
                        [$start->format('Y-m-d'), $end->format('Y-m-d')]
                    );
            })
                ->orWhereHas('invoiceItem.invoice', function ($subQuery) use ($start, $end, $company) {
                    $subQuery->where('paid_status', Invoice::STATUS_PAID)
                        ->when($company !== null, fn ($query) => $query->where('invoices.company_id', $company))
                        ->whereBetween(
                            'invoice_date',
                            [$start->format('Y-m-d'), $end->format('Y-m-d')]
                        );
                });
        });
    }

    public function scopeWhereInvoicesFilters(Builder $query, array $filters): void
    {
        $filters = collect($filters);

        if ($filters->get('from_date') && $filters->get('to_date')) {
            $start = Carbon::createFromFormat('Y-m-d', $filters->get('from_date'));
            $end = Carbon::createFromFormat('Y-m-d', $filters->get('to_date'));
            $query->invoicesBetween($start, $end, $filters->get('company_id'));
        }
    }
}
