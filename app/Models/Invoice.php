<?php

namespace App\Models;

use App;
use App\Support\HtmlSanitizer;
use App\Traits\CachesDetailPayload;
use App\Traits\FinancialAuditable;
use App\Traits\GeneratesPdfTrait;
use App\Traits\HasCustomFieldsTrait;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Nwidart\Modules\Facades\Module;
use OwenIt\Auditing\Auditable;
use OwenIt\Auditing\Contracts\Auditable as AuditableContract;
use Spatie\MediaLibrary\HasMedia;
use Spatie\MediaLibrary\InteractsWithMedia;

class Invoice extends Model implements HasMedia, AuditableContract
{
    use HasFactory;
    use InteractsWithMedia;
    use GeneratesPdfTrait;
    use Auditable;
    use FinancialAuditable;
    use HasCustomFieldsTrait;
    use CachesDetailPayload;

    protected static function detailCacheEntity(): string
    {
        return 'invoice';
    }

    /**
     * @return array<int, array{entity: string, company_id: int|string, id: int|string}>
     */
    protected function detailCacheTargets(): array
    {
        return static::detailCacheTargetsForInvoices([$this]);
    }

    /**
     * @param iterable<int, Invoice> $invoices
     * @return array<int, array{entity: string, company_id: int|string, id: int|string}>
     */
    public static function detailCacheTargetsForInvoices(iterable $invoices): array
    {
        $targets = [];
        $invoiceIdsByCompany = [];

        foreach ($invoices as $invoice) {
            if ($invoice->company_id === null || $invoice->getKey() === null) {
                continue;
            }

            $targets[] = [
                'entity' => 'invoice',
                'company_id' => $invoice->company_id,
                'id' => $invoice->getKey(),
            ];
            $invoiceIdsByCompany[$invoice->company_id][] = $invoice->getKey();
        }

        foreach ($invoiceIdsByCompany as $companyId => $invoiceIds) {
            $paymentIds = Payment::whereCompany($companyId)
                ->whereIn('invoice_id', $invoiceIds)
                ->pluck('id');

            foreach ($paymentIds as $paymentId) {
                $targets[] = [
                    'entity' => 'payment',
                    'company_id' => $companyId,
                    'id' => $paymentId,
                ];
            }
        }

        return $targets;
    }

    public static function flushCompanyDetailCachesAfterCommit(int|string $companyId): void
    {
        $targets = [];

        foreach (static::whereCompany($companyId)->pluck('id') as $invoiceId) {
            $targets[] = [
                'entity' => 'invoice',
                'company_id' => $companyId,
                'id' => $invoiceId,
            ];
        }

        foreach (Payment::whereCompany($companyId)->pluck('id') as $paymentId) {
            $targets[] = [
                'entity' => 'payment',
                'company_id' => $companyId,
                'id' => $paymentId,
            ];
        }

        static::flushDetailCacheTargetsAfterCommit($targets);
    }

    /**
     * Flush cached invoice detail payloads whose taxes reference a changed tax type.
     */
    public static function flushTaxTypeDetailCachesAfterCommit(TaxType $taxType): void
    {
        $taxes = Tax::whereCompany($taxType->company_id)
            ->where('tax_type_id', $taxType->getKey())
            ->get(['invoice_id', 'invoice_item_id']);

        $invoiceIds = $taxes->pluck('invoice_id')->filter()->all();

        if (($itemIds = $taxes->pluck('invoice_item_id')->filter()->unique()->all()) !== []) {
            $invoiceIds = array_merge(
                $invoiceIds,
                InvoiceItem::whereIn('id', $itemIds)->pluck('invoice_id')->filter()->all()
            );
        }

        $invoiceIds = array_values(array_unique($invoiceIds));

        if ($invoiceIds === []) {
            return;
        }

        static::flushDetailCacheTargetsAfterCommit(
            static::detailCacheTargetsForInvoices(
                static::whereCompany($taxType->company_id)->whereIn('id', $invoiceIds)->get(['id', 'company_id'])
            )
        );
    }

    public const STATUS_DRAFT = 'DRAFT';
    public const STATUS_SENT = 'SENT';
    public const STATUS_VIEWED = 'VIEWED';
    public const STATUS_COMPLETED = 'COMPLETED';

    public const STATUS_UNPAID = 'UNPAID';
    public const STATUS_PARTIALLY_PAID = 'PARTIALLY_PAID';
    public const STATUS_PAID = 'PAID';

    protected $guarded = [
        'id',
    ];

    protected $appends = [
        'formattedCreatedAt',
        'formattedInvoiceDate',
        'formattedDueDate',
        'invoicePdfUrl',
    ];

    protected function casts(): array
    {
        return [
            'invoice_date' => 'datetime:Y-m-d',
            'due_date' => 'datetime:Y-m-d',
            'total' => 'integer',
            'tax' => 'integer',
            'sub_total' => 'integer',
            'discount' => 'float',
            'discount_val' => 'integer',
            'exchange_rate' => 'float',
            'overdue' => 'boolean',
            'viewed' => 'boolean',
            'sent' => 'boolean',
        ];
    }

    public function transformAudit(array $data): array
    {
        return $this->financialTransformAudit($data);
    }

    public function transactions(): HasMany
    {
        return $this->hasMany(Transaction::class);
    }

    public function emailLogs(): MorphMany
    {
        return $this->morphMany('App\Models\EmailLog', 'mailable');
    }

    public function items(): HasMany
    {
        return $this->hasMany(InvoiceItem::class);
    }

    public function taxes(): HasMany
    {
        return $this->hasMany(Tax::class);
    }

    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class);
    }

    public function currency(): BelongsTo
    {
        return $this->belongsTo(Currency::class);
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class, 'customer_id');
    }

    public function recurringInvoice(): BelongsTo
    {
        return $this->belongsTo(RecurringInvoice::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'creator_id');
    }

    public function getInvoicePdfUrlAttribute(): string
    {
        return url('/invoices/pdf/'.$this->unique_hash);
    }

    public function getPaymentModuleEnabledAttribute(): bool
    {
        if (Module::has('Payments')) {
            return Module::isEnabled('Payments');
        }

        return false;
    }

    public function getAllowEditAttribute(): bool
    {
        $retrospective_edit = CompanySetting::getSetting('retrospective_edits', $this->company_id);

        $allowed = true;

        $status = [
            self::STATUS_DRAFT,
            self::STATUS_SENT,
            self::STATUS_VIEWED,
            self::STATUS_COMPLETED,
        ];

        if ($retrospective_edit == 'disable_on_invoice_sent' && (in_array($this->status, $status)) && ($this->paid_status === Invoice::STATUS_PARTIALLY_PAID || $this->paid_status === Invoice::STATUS_PAID)) {
            $allowed = false;
        } elseif ($retrospective_edit == 'disable_on_invoice_partial_paid' && ($this->paid_status === Invoice::STATUS_PARTIALLY_PAID || $this->paid_status === Invoice::STATUS_PAID)) {
            $allowed = false;
        } elseif ($retrospective_edit == 'disable_on_invoice_paid' && $this->paid_status === Invoice::STATUS_PAID) {
            $allowed = false;
        }

        return $allowed;
    }

    public function getPreviousStatus(): string
    {
        if ($this->viewed) {
            return self::STATUS_VIEWED;
        } elseif ($this->sent) {
            return self::STATUS_SENT;
        } else {
            return self::STATUS_DRAFT;
        }
    }

    public function getFormattedNotesAttribute($value): ?string
    {
        return $this->getNotes();
    }

    public function getFormattedCreatedAtAttribute($value): ?string
    {
        $dateFormat = CompanySetting::getSetting('carbon_date_format', $this->company_id);

        return Carbon::parse($this->created_at)->format($dateFormat);
    }

    public function getFormattedDueDateAttribute($value): ?string
    {
        $dateFormat = CompanySetting::getSetting('carbon_date_format', $this->company_id);

        return Carbon::parse($this->due_date)->format($dateFormat);
    }

    public function getFormattedInvoiceDateAttribute($value): ?string
    {
        $dateFormat = CompanySetting::getSetting('carbon_date_format', $this->company_id);

        return Carbon::parse($this->invoice_date)->format($dateFormat);
    }

    public function scopeWhereStatus(Builder $query, string $status): Builder
    {
        return $query->where('invoices.status', $status);
    }

    public function scopeWherePaidStatus(Builder $query, string $status): Builder
    {
        return $query->where('invoices.paid_status', $status);
    }

    public function scopeWhereDueStatus(Builder $query, string $status): Builder
    {
        return $query->whereIn('invoices.paid_status', [
            self::STATUS_UNPAID,
            self::STATUS_PARTIALLY_PAID,
        ]);
    }

    public function scopeWhereInvoiceNumber(Builder $query, string $invoiceNumber): Builder
    {
        return $query->where('invoices.invoice_number', 'LIKE', '%'.$invoiceNumber.'%');
    }

    public function scopeInvoicesBetween(Builder $query, Carbon $start, Carbon $end): Builder
    {
        return $query->whereBetween(
            'invoices.invoice_date',
            [$start->format('Y-m-d'), $end->format('Y-m-d')]
        );
    }

    public function scopeWhereSearch(Builder $query, string $search): void
    {
        foreach (explode(' ', $search) as $term) {
            $query->whereHas('customer', function ($query) use ($term) {
                $query->where('name', 'LIKE', '%'.$term.'%')
                    ->orWhere('contact_name', 'LIKE', '%'.$term.'%')
                    ->orWhere('company_name', 'LIKE', '%'.$term.'%');
            });
        }
    }

    public function scopeWhereOrder(Builder $query, string $orderByField, string $orderBy): void
    {
        $query->orderBy($orderByField, $orderBy);
    }

    public function scopeWhereInvoice(Builder $query, int|string $invoice_id): Builder
    {
        return $query->where('invoices.id', $invoice_id);
    }

    public function scopeWhereCompany(Builder $query, int|string $company): Builder
    {
        return $query->where('invoices.company_id', $company);
    }

    public function scopeWhereCompanyId(Builder $query, int|string $company): Builder
    {
        return $query->where('invoices.company_id', $company);
    }

    public function scopeWhereCustomer(Builder $query, int|string $customer_id): Builder
    {
        return $query->where('invoices.customer_id', $customer_id);
    }

    public function scopePaginateData(Builder $query, int|string|null $limit = null): mixed
    {
        $limit = $limit === 'all' ? 100 : filter_var($limit, FILTER_VALIDATE_INT);
        $limit = $limit !== false && $limit > 0 ? min($limit, 100) : 10;

        return $query->paginate($limit);
    }

    public function scopeApplyFilters(Builder $query, array $filters): void
    {
        $filters = collect($filters);

        if ($filters->get('search')) {
            $query->whereSearch($filters->get('search'));
        }

        if ($filters->get('status')) {
            if (
                $filters->get('status') == self::STATUS_UNPAID ||
                $filters->get('status') == self::STATUS_PARTIALLY_PAID ||
                $filters->get('status') == self::STATUS_PAID
            ) {
                $query->wherePaidStatus($filters->get('status'));
            } elseif ($filters->get('status') == 'DUE') {
                $query->whereDueStatus($filters->get('status'));
            } else {
                $query->whereStatus($filters->get('status'));
            }
        }

        if ($filters->get('paid_status') && $filters->get('paid_status') !== 'all') {
            $query->wherePaidStatus($filters->get('paid_status'));
        }

        if ($filters->get('invoice_id')) {
            $query->whereInvoice($filters->get('invoice_id'));
        }

        if ($filters->get('invoice_number') !== null && $filters->get('invoice_number') !== '') {
            $query->whereInvoiceNumber($filters->get('invoice_number'));
        }

        if ($filters->get('from_date') && $filters->get('to_date')) {
            $start = Carbon::createFromFormat('Y-m-d', $filters->get('from_date'));
            $end = Carbon::createFromFormat('Y-m-d', $filters->get('to_date'));
            $query->invoicesBetween($start, $end);
        }

        if ($filters->get('customer_id')) {
            $query->whereCustomer($filters->get('customer_id'));
        }

        if ($filters->get('orderByField') || $filters->get('orderBy')) {
            $field = $filters->get('orderByField') ? $filters->get('orderByField') : 'sequence_number';
            $orderBy = $filters->get('orderBy') ? $filters->get('orderBy') : 'desc';
            $query->whereOrder($field, $orderBy);
        }
    }

    public function sendInvoiceData(array $data, bool $withAttachment = true): array
    {
        $data['company_id'] = $this->company_id;
        $data['invoice'] = $this->toArray();
        $data['customer'] = $this->customer->toArray();
        $data['company'] = $this->company?->toArray() ?? Company::find($this->company_id)?->toArray();
        $data['subject'] = $this->getEmailString($data['subject'], false);
        $data['body'] = $this->getEmailString($data['body']);
        $data['attach'] = [
            'enabled' => $this->getEmailAttachmentSetting(),
            'data' => $withAttachment && $this->getEmailAttachmentSetting()
                ? $this->getPDFData()
                : null,
        ];

        return $data;
    }

    public function getPDFData(bool $preview = false)
    {
        $this->loadMissing([
            'items.taxes',
            'taxes',
            'customer.company',
            'customer.currency',
            'customer.billingAddress.country',
            'customer.shippingAddress.country',
            'company.address.country',
        ]);

        $taxes = collect();

        if ($this->tax_per_item === 'YES') {
            foreach ($this->items as $item) {
                foreach ($item->taxes as $tax) {
                    $found = $taxes->filter(function ($item) use ($tax) {
                        return $item->tax_type_id == $tax->tax_type_id;
                    })->first();

                    if ($found) {
                        $found->amount += $tax->amount;
                    } else {
                        $taxes->push($tax);
                    }
                }
            }
        }

        $invoiceTemplate = self::find($this->id)->template_name;

        $company = Company::find($this->company_id);
        $locale = CompanySetting::getSetting('language', $company->id);
        $customFields = CustomField::whereCompany($this->company_id)
            ->where('model_type', 'Item')
            ->get();

        App::setLocale($locale);

        $logo = $preview ? $company->logo : $company->logo_path;

        view()->share([
            'invoice' => $this,
            'customFields' => $customFields,
            'company_address' => $this->getCompanyAddress(),
            'shipping_address' => $this->getCustomerShippingAddress(),
            'billing_address' => $this->getCustomerBillingAddress(),
            'notes' => $this->getNotes(),
            'logo' => $logo ?? null,
            'taxes' => $taxes,
        ]);

        if ($preview) {
            return view('app.pdf.invoice.'.$invoiceTemplate);
        }

        return PDF::loadView('app.pdf.invoice.'.$invoiceTemplate);
    }

    public function getEmailAttachmentSetting()
    {
        $invoiceAsAttachment = CompanySetting::getSetting('invoice_email_attachment', $this->company_id);

        if ($invoiceAsAttachment == 'NO') {
            return false;
        }

        return true;
    }

    public function getCompanyAddress()
    {
        if ($this->company && (! $this->company->address()->exists())) {
            return false;
        }

        $format = CompanySetting::getSetting('invoice_company_address_format', $this->company_id);

        return $this->getFormattedString($format);
    }

    public function getCustomerShippingAddress()
    {
        if ($this->customer && (! $this->customer->shippingAddress()->exists())) {
            return false;
        }

        $format = CompanySetting::getSetting('invoice_shipping_address_format', $this->company_id);

        return $this->getFormattedString($format);
    }

    public function getCustomerBillingAddress()
    {
        if ($this->customer && (! $this->customer->billingAddress()->exists())) {
            return false;
        }

        $format = CompanySetting::getSetting('invoice_billing_address_format', $this->company_id);

        return $this->getFormattedString($format);
    }

    public function getNotes()
    {
        return $this->getFormattedString($this->notes);
    }

    public function getEmailString($body, bool $sanitize = true)
    {
        $values = array_merge($this->getFieldsArray(), $this->getExtraFields());

        $body = strtr($body, $values);

        $body = preg_replace('/{(.*?)}/', '', $body);

        return $sanitize ? HtmlSanitizer::sanitize($body) : $body;
    }

    public function getExtraFields()
    {
        return [
            '{INVOICE_DATE}' => $this->formattedInvoiceDate,
            '{INVOICE_DUE_DATE}' => $this->formattedDueDate,
            '{INVOICE_NUMBER}' => $this->invoice_number,
            '{INVOICE_REF_NUMBER}' => $this->reference_number,
        ];
    }

    public static function invoiceTemplates()
    {
        $templates = Storage::disk('views')->files('/app/pdf/invoice');
        $invoiceTemplates = [];

        foreach ($templates as $key => $template) {
            $templateName = Str::before(basename($template), '.blade.php');
            $invoiceTemplates[$key]['name'] = $templateName;
            $invoiceTemplates[$key]['path'] = vite_asset('img/PDF/'.$templateName.'.png');
        }

        return $invoiceTemplates;
    }

    public function addInvoicePayment($amount)
    {
        $this->due_amount += $amount;
        $this->base_due_amount = $this->due_amount * $this->exchange_rate;

        $this->changeInvoiceStatus($this->due_amount);
    }

    public function subtractInvoicePayment($amount)
    {
        $this->due_amount -= $amount;
        $this->base_due_amount = $this->due_amount * $this->exchange_rate;

        $this->changeInvoiceStatus($this->due_amount);
    }

    public function changeInvoiceStatus($amount)
    {
        if ($amount < 0) {
            return [
                'error' => 'invalid_amount',
            ];
        }

        if ($amount == 0) {
            $this->status = Invoice::STATUS_COMPLETED;
            $this->paid_status = Invoice::STATUS_PAID;
            $this->overdue = false;
        } elseif ($amount == $this->total) {
            $this->status = $this->getPreviousStatus();
            $this->paid_status = Invoice::STATUS_UNPAID;
        } else {
            $this->status = $this->getPreviousStatus();
            $this->paid_status = Invoice::STATUS_PARTIALLY_PAID;
        }

        $this->save();
    }
}
