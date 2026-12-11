<?php

namespace App\Models;

use App\Jobs\GeneratePaymentPdfJob;
use App\Services\SerialNumberFormatter;
use App\Support\HtmlSanitizer;
use App\Traits\CachesDetailPayload;
use App\Traits\FinancialAuditable;
use App\Traits\GeneratesPdfTrait;
use App\Traits\HasCustomFieldsTrait;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\Carbon;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\DB;
use OwenIt\Auditing\Auditable;
use OwenIt\Auditing\Contracts\Auditable as AuditableContract;
use Spatie\MediaLibrary\HasMedia;
use Spatie\MediaLibrary\InteractsWithMedia;
use Vinkla\Hashids\Facades\Hashids;

class Payment extends Model implements HasMedia, AuditableContract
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
        return 'payment';
    }

    /**
     * @return array<int, array{entity: string, company_id: int|string, id: int|string}>
     */
    protected function detailCacheTargets(): array
    {
        if ($this->company_id === null || $this->getKey() === null) {
            return [];
        }

        $targets = [
            [
                'entity' => 'payment',
                'company_id' => $this->company_id,
                'id' => $this->getKey(),
            ],
        ];

        $invoiceIds = array_unique(array_filter([
            $this->invoice_id,
            $this->getOriginal('invoice_id'),
        ], static fn (mixed $id): bool => $id !== null && $id !== ''));

        foreach ($invoiceIds as $invoiceId) {
            $targets[] = [
                'entity' => 'invoice',
                'company_id' => $this->company_id,
                'id' => $invoiceId,
            ];
        }

        return $targets;
    }

    /**
     * Flush cached payment detail payloads whose embedded payment method was renamed.
     */
    public static function flushPaymentMethodDetailCachesAfterCommit(PaymentMethod $paymentMethod): void
    {
        $targets = static::whereCompany($paymentMethod->company_id)
            ->where('payment_method_id', $paymentMethod->getKey())
            ->get(['id', 'company_id'])
            ->map(fn (Payment $payment): array => [
                'entity' => 'payment',
                'company_id' => $payment->company_id,
                'id' => $payment->id,
            ])
            ->all();

        static::flushDetailCacheTargetsAfterCommit($targets);
    }

    public const PAYMENT_MODE_CHECK = 'CHECK';
    public const PAYMENT_MODE_OTHER = 'OTHER';
    public const PAYMENT_MODE_CASH = 'CASH';
    public const PAYMENT_MODE_CREDIT_CARD = 'CREDIT_CARD';
    public const PAYMENT_MODE_BANK_TRANSFER = 'BANK_TRANSFER';

    protected $guarded = ['id'];

    protected $appends = [
        'formattedCreatedAt',
        'formattedPaymentDate',
        'paymentPdfUrl',
    ];

    protected function casts(): array
    {
        return [
            'payment_date' => 'datetime:Y-m-d',
            'notes' => 'string',
            'exchange_rate' => 'float',
            'amount' => 'integer',
            'base_amount' => 'integer',
        ];
    }

    public function transformAudit(array $data): array
    {
        return $this->financialTransformAudit($data);
    }

    protected static function booted(): void
    {
        static::created(function ($payment) {
            GeneratePaymentPdfJob::dispatch($payment)->afterCommit();
        });

        static::updated(function ($payment) {
            GeneratePaymentPdfJob::dispatch($payment, true)->afterCommit();
        });
    }

    public function setSettingsAttribute($value): void
    {
        if ($value) {
            $this->attributes['settings'] = json_encode($value);
        }
    }

    public function getFormattedCreatedAtAttribute($value): string
    {
        $dateFormat = CompanySetting::getSetting('carbon_date_format', $this->company_id) ?? 'Y-m-d';

        return Carbon::parse($this->created_at)->format($dateFormat);
    }

    public function getFormattedPaymentDateAttribute($value): string
    {
        $dateFormat = CompanySetting::getSetting('carbon_date_format', $this->company_id) ?? 'Y-m-d';

        return Carbon::parse($this->payment_date)->format($dateFormat);
    }

    public function getPaymentPdfUrlAttribute(): string
    {
        return url('/payments/pdf/'.$this->unique_hash);
    }

    public function transaction(): BelongsTo
    {
        return $this->belongsTo(Transaction::class);
    }

    public function emailLogs(): MorphMany
    {
        return $this->morphMany('App\Models\EmailLog', 'mailable');
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class, 'customer_id');
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'creator_id');
    }

    public function currency(): BelongsTo
    {
        return $this->belongsTo(Currency::class);
    }

    public function paymentMethod(): BelongsTo
    {
        return $this->belongsTo(PaymentMethod::class);
    }

    public function sendPaymentData(array $data, bool $withAttachment = true): array
    {
        $data['company_id'] = $this->company_id;
        $data['payment'] = $this->toArray();
        $data['user'] = $this->customer->toArray();
        $data['company'] = $this->company?->toArray() ?? Company::find($this->company_id)?->toArray();
        $data['body'] = $this->getEmailBody($data['body']);
        $data['attach'] = [
            'enabled' => $this->getEmailAttachmentSetting(),
            'data' => $withAttachment && $this->getEmailAttachmentSetting()
                ? $this->getPDFData()
                : null,
        ];

        return $data;
    }

    public function scopeWhereSearch(Builder $query, string $search): Builder
    {
        foreach (explode(' ', $search) as $term) {
            $query->whereHas('customer', function ($query) use ($term) {
                $query->where('name', 'LIKE', '%'.$term.'%')
                    ->orWhere('contact_name', 'LIKE', '%'.$term.'%')
                    ->orWhere('company_name', 'LIKE', '%'.$term.'%');
            });
        }

        return $query;
    }

    public function scopePaymentNumber(Builder $query, string $paymentNumber): Builder
    {
        return $query->where('payments.payment_number', 'LIKE', '%'.$paymentNumber.'%');
    }

    public function scopePaymentMethod(Builder $query, int|string $paymentMethodId): Builder
    {
        return $query->where('payments.payment_method_id', $paymentMethodId);
    }

    public function scopePaginateData(Builder $query, int|string|null $limit = null): LengthAwarePaginator|Collection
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

        if ($filters->get('payment_number')) {
            $query->paymentNumber($filters->get('payment_number'));
        }

        if ($filters->get('payment_id')) {
            $query->wherePayment($filters->get('payment_id'));
        }

        if ($filters->get('payment_method_id')) {
            $query->paymentMethod($filters->get('payment_method_id'));
        }

        if ($filters->get('customer_id')) {
            $query->whereCustomer($filters->get('customer_id'));
        }

        if ($filters->get('from_date') && $filters->get('to_date')) {
            $start = Carbon::createFromFormat('Y-m-d', $filters->get('from_date'));
            $end = Carbon::createFromFormat('Y-m-d', $filters->get('to_date'));
            $query->paymentsBetween($start, $end);
        }

        if ($filters->get('orderByField') || $filters->get('orderBy')) {
            $field = $filters->get('orderByField') ? $filters->get('orderByField') : 'sequence_number';
            $orderBy = $filters->get('orderBy') ? $filters->get('orderBy') : 'desc';
            $query->whereOrder($field, $orderBy);
        }
    }

    public function scopePaymentsBetween(Builder $query, Carbon $start, Carbon $end): Builder
    {
        return $query->whereBetween(
            'payments.payment_date',
            [$start->format('Y-m-d'), $end->format('Y-m-d')]
        );
    }

    public function scopeWhereOrder(Builder $query, string $orderByField, string $orderBy): Builder
    {
        return $query->orderBy($orderByField, $orderBy);
    }

    public function scopeWherePayment(Builder $query, int|string $payment_id): Builder
    {
        return $query->where('payments.id', $payment_id);
    }

    public function scopeWhereCompany(Builder $query, int|string $company): Builder
    {
        return $query->where('payments.company_id', $company);
    }

    public function scopeWhereCustomer(Builder $query, int|string $customer_id): Builder
    {
        return $query->where('payments.customer_id', $customer_id);
    }

    public function getPDFData(bool $preview = false): View|\Barryvdh\DomPDF\PDF
    {
        $this->loadMissing([
            'customer.company',
            'customer.currency',
            'customer.billingAddress.country',
            'customer.shippingAddress.country',
            'company.address.country',
            'paymentMethod',
            'invoice',
        ]);

        $company = Company::find($this->company_id);
        $locale = CompanySetting::getSetting('language', $company->id);

        App::setLocale($locale);

        $logo = $preview ? $company->logo : $company->logo_path;

        view()->share([
            'payment' => $this,
            'company_address' => $this->getCompanyAddress(),
            'billing_address' => $this->getCustomerBillingAddress(),
            'notes' => $this->getNotes(),
            'logo' => $logo ?? null,
        ]);

        if ($preview) {
            return view('app.pdf.payment.payment');
        }

        return PDF::loadView('app.pdf.payment.payment');
    }

    public function getCompanyAddress(): string|false
    {
        if ($this->company && (! $this->company->address()->exists())) {
            return false;
        }

        $format = CompanySetting::getSetting('payment_company_address_format', $this->company_id);

        return $this->getFormattedString($format);
    }

    public function getCustomerBillingAddress(): string|false
    {
        if ($this->customer && (! $this->customer->billingAddress()->exists())) {
            return false;
        }

        $format = CompanySetting::getSetting('payment_from_customer_address_format', $this->company_id);

        return $this->getFormattedString($format);
    }

    public function getEmailAttachmentSetting(): bool
    {
        $paymentAsAttachment = CompanySetting::getSetting('payment_email_attachment', $this->company_id);

        if ($paymentAsAttachment == 'NO') {
            return false;
        }

        return true;
    }

    public function getNotes(): string
    {
        return $this->getFormattedString($this->notes);
    }

    public function getEmailBody(?string $body): string
    {
        $values = array_merge($this->getFieldsArray(), $this->getExtraFields());

        $body = strtr($body ?? '', $values);

        return HtmlSanitizer::sanitize(preg_replace('/{(.*?)}/', '', $body));
    }

    public function getExtraFields(): array
    {
        $currency = $this->currency;
        $precision = $currency?->precision ?? 2;
        $amount = ($this->amount ?? 0) / 100;
        $formattedAmount = number_format(
            $amount,
            $precision,
            $currency?->decimal_separator ?? '.',
            $currency?->thousand_separator ?? ','
        );

        return [
            '{PAYMENT_DATE}' => $this->formattedPaymentDate,
            '{PAYMENT_MODE}' => $this->paymentMethod ? $this->paymentMethod->name : null,
            '{PAYMENT_NUMBER}' => $this->payment_number,
            '{PAYMENT_AMOUNT}' => $formattedAmount,
        ];
    }

    public static function generatePayment(Transaction $transaction, int|string|null $paymentMethodId = null): self
    {
        return DB::transaction(function () use ($transaction, $paymentMethodId): self {
            $invoice = Invoice::find($transaction->invoice_id);

            if ((int) $invoice->due_amount <= 0) {
                throw new \RuntimeException('Invoice has no due amount to pay.');
            }

            $serial = (new SerialNumberFormatter())
                ->setModel(new Payment())
                ->setCompany($invoice->company_id)
                ->setCustomer($invoice->customer_id)
                ->setNextNumbers();

            $data['payment_number'] = $serial->getNextNumber();
            $data['payment_date'] = Carbon::now()->format('Y-m-d');
            $data['amount'] = $invoice->due_amount;
            $data['invoice_id'] = $invoice->id;
            $data['payment_method_id'] = $paymentMethodId;
            $data['customer_id'] = $invoice->customer_id;
            $data['exchange_rate'] = $invoice->exchange_rate;
            $data['base_amount'] = $data['amount'] * $data['exchange_rate'];
            $data['currency_id'] = $invoice->currency_id;
            $data['company_id'] = $invoice->company_id;
            $data['transaction_id'] = $transaction->id;

            $payment = Payment::create($data);
            $payment->unique_hash = Hashids::connection(Payment::class)->encode($payment->id);
            $payment->sequence_number = $serial->nextSequenceNumber;
            $payment->customer_sequence_number = $serial->nextCustomerSequenceNumber;
            $payment->save();

            $invoice->subtractInvoicePayment($invoice->due_amount);

            return $payment;
        });
    }
}
