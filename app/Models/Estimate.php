<?php

namespace App\Models;

use App\Actions\Estimate\CreateEstimate;
use App\Actions\Estimate\DeleteEstimates;
use App\Actions\Estimate\UpdateEstimate;
use App\Data\Estimate\EstimateData;
use App\Http\Requests\EstimatesRequest;
use App\Mail\SendEstimateMail;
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
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Spatie\MediaLibrary\HasMedia;
use Spatie\MediaLibrary\InteractsWithMedia;

class Estimate extends Model implements HasMedia
{
    use HasFactory;
    use InteractsWithMedia;
    use GeneratesPdfTrait;
    use HasCustomFieldsTrait;

    public const STATUS_DRAFT = 'DRAFT';
    public const STATUS_SENT = 'SENT';
    public const STATUS_VIEWED = 'VIEWED';
    public const STATUS_EXPIRED = 'EXPIRED';
    public const STATUS_ACCEPTED = 'ACCEPTED';
    public const STATUS_REJECTED = 'REJECTED';

    public static function allowedTransitions(): array
    {
        return [
            self::STATUS_DRAFT => [self::STATUS_SENT, self::STATUS_VIEWED],
            self::STATUS_SENT => [self::STATUS_VIEWED, self::STATUS_ACCEPTED, self::STATUS_REJECTED, self::STATUS_EXPIRED],
            self::STATUS_VIEWED => [self::STATUS_ACCEPTED, self::STATUS_REJECTED, self::STATUS_EXPIRED],
            self::STATUS_ACCEPTED => [],
            self::STATUS_REJECTED => [self::STATUS_DRAFT],
            self::STATUS_EXPIRED => [self::STATUS_DRAFT],
        ];
    }

    public function canTransitionTo(string $newStatus): bool
    {
        if ($this->status === $newStatus) {
            return true;
        }

        $transitions = self::allowedTransitions();

        return in_array($newStatus, $transitions[$this->status] ?? [], true);
    }

    protected $appends = [
        'formattedExpiryDate',
        'formattedEstimateDate',
        'estimatePdfUrl',
    ];

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'estimate_date' => 'datetime:Y-m-d',
            'expiry_date' => 'datetime:Y-m-d',
            'total' => 'integer',
            'tax' => 'integer',
            'sub_total' => 'integer',
            'discount' => 'float',
            'discount_val' => 'integer',
            'exchange_rate' => 'float',
        ];
    }

    public function getEstimatePdfUrlAttribute(): string
    {
        return url('/estimates/pdf/'.$this->unique_hash);
    }

    public function emailLogs(): MorphMany
    {
        return $this->morphMany('App\Models\EmailLog', 'mailable');
    }

    public function items(): HasMany
    {
        return $this->hasMany(EstimateItem::class);
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class, 'customer_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'creator_id');
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function currency(): BelongsTo
    {
        return $this->belongsTo(Currency::class);
    }

    public function taxes(): HasMany
    {
        return $this->hasMany(Tax::class);
    }

    public function getFormattedExpiryDateAttribute($value): string
    {
        $dateFormat = CompanySetting::getSetting('carbon_date_format', $this->company_id);

        return Carbon::parse($this->expiry_date)->format($dateFormat);
    }

    public function getFormattedEstimateDateAttribute($value): string
    {
        $dateFormat = CompanySetting::getSetting('carbon_date_format', $this->company_id);

        return Carbon::parse($this->estimate_date)->format($dateFormat);
    }

    public function scopeEstimatesBetween(Builder $query, Carbon $start, Carbon $end): Builder
    {
        return $query->whereBetween(
            'estimates.estimate_date',
            [$start->format('Y-m-d'), $end->format('Y-m-d')]
        );
    }

    public function scopeWhereStatus(Builder $query, string $status): Builder
    {
        return $query->where('estimates.status', $status);
    }

    public function scopeWhereEstimateNumber(Builder $query, string $estimateNumber): Builder
    {
        return $query->where('estimates.estimate_number', 'LIKE', '%'.$estimateNumber.'%');
    }

    public function scopeWhereEstimate(Builder $query, int|string $estimate_id): Builder
    {
        return $query->where('estimates.id', $estimate_id);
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

    public function scopeApplyFilters(Builder $query, array $filters): void
    {
        $filters = collect($filters);

        if ($filters->get('search')) {
            $query->whereSearch($filters->get('search'));
        }

        if ($filters->get('estimate_number')) {
            $query->whereEstimateNumber($filters->get('estimate_number'));
        }

        if ($filters->get('status')) {
            $query->whereStatus($filters->get('status'));
        }

        if ($filters->get('estimate_id')) {
            $query->whereEstimate($filters->get('estimate_id'));
        }

        if ($filters->get('from_date') && $filters->get('to_date')) {
            $start = Carbon::createFromFormat('Y-m-d', $filters->get('from_date'));
            $end = Carbon::createFromFormat('Y-m-d', $filters->get('to_date'));
            $query->estimatesBetween($start, $end);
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

    public function scopeWhereOrder(Builder $query, string $orderByField, string $orderBy): Builder
    {
        return $query->orderBy($orderByField, $orderBy);
    }

    public function scopeWhereCompany(Builder $query): Builder
    {
        return $query->where('estimates.company_id', request()->header('company'));
    }

    public function scopeWhereCustomer(Builder $query, int|string $customer_id): Builder
    {
        return $query->where('estimates.customer_id', $customer_id);
    }

    public function scopePaginateData(Builder $query, int|string|null $limit = null): LengthAwarePaginator|Collection
    {
        if ($limit == 'all') {
            return $query->get();
        }

        return $query->paginate($limit);
    }

    public static function createEstimate(Request $request): self
    {
        $data = $request instanceof EstimatesRequest
            ? EstimateData::fromRequest($request)
            : new EstimateData(
                customer_id: (int) $request->input('customer_id'),
                estimate_date: (string) $request->input('estimate_date'),
                estimate_number: (string) $request->input('estimate_number'),
                template_name: (string) $request->input('template_name'),
                sub_total: (float) $request->input('sub_total'),
                total: (float) $request->input('total'),
                tax: (float) $request->input('tax'),
                discount: (float) ($request->input('discount') ?? 0),
                discount_val: (float) ($request->input('discount_val') ?? 0),
                items: (array) ($request->input('items') ?? []),
                expiry_date: $request->input('expiry_date'),
                discount_type: $request->input('discount_type'),
                exchange_rate: $request->input('exchange_rate'),
                currency_id: $request->input('currency_id') ? (int) $request->input('currency_id') : null,
                reference_number: $request->input('reference_number'),
                notes: $request->input('notes'),
                taxes: (array) ($request->input('taxes') ?? []),
                customFields: (array) ($request->input('customFields') ?? []),
                estimateSend: $request->has('estimateSend'),
                rawPayload: method_exists($request, 'getEstimatePayload') ? $request->getEstimatePayload() : $request->all(),
            );

        return (new CreateEstimate())($data, $request->header('company'));
    }

    public function updateEstimate(Request $request): self
    {
        $data = $request instanceof EstimatesRequest
            ? EstimateData::fromRequest($request)
            : new EstimateData(
                customer_id: (int) $request->input('customer_id'),
                estimate_date: (string) $request->input('estimate_date'),
                estimate_number: (string) $request->input('estimate_number'),
                template_name: (string) $request->input('template_name'),
                sub_total: (float) $request->input('sub_total'),
                total: (float) $request->input('total'),
                tax: (float) $request->input('tax'),
                discount: (float) ($request->input('discount') ?? 0),
                discount_val: (float) ($request->input('discount_val') ?? 0),
                items: (array) ($request->input('items') ?? []),
                expiry_date: $request->input('expiry_date'),
                discount_type: $request->input('discount_type'),
                exchange_rate: $request->input('exchange_rate'),
                currency_id: $request->input('currency_id') ? (int) $request->input('currency_id') : null,
                reference_number: $request->input('reference_number'),
                notes: $request->input('notes'),
                taxes: (array) ($request->input('taxes') ?? []),
                customFields: (array) ($request->input('customFields') ?? []),
                estimateSend: $request->has('estimateSend'),
                rawPayload: method_exists($request, 'getEstimatePayload') ? $request->getEstimatePayload() : $request->all(),
            );

        return (new UpdateEstimate())($this, $data, $request->header('company'));
    }

    public static function deleteEstimates(array $ids): bool
    {
        return (new DeleteEstimates())($ids);
    }

    public static function createItems(self $estimate, array|Request $items, float|int|null $exchange_rate = 1.0, ?string $companyId = null): void
    {
        $estimateItems = $items instanceof Request ? $items->items : $items;
        $companyId = $companyId ?? ($items instanceof Request ? $items->header('company') : $estimate->company_id);
        $exchange_rate = (float) ($exchange_rate ?? $estimate->exchange_rate ?? 1.0);

        foreach ($estimateItems as $estimateItem) {
            $estimateItem['company_id'] = $companyId;
            $estimateItem['exchange_rate'] = $exchange_rate;
            $estimateItem['base_price'] = ($estimateItem['price'] ?? 0) * $exchange_rate;
            $estimateItem['base_discount_val'] = ($estimateItem['discount_val'] ?? 0) * $exchange_rate;
            $estimateItem['base_tax'] = ($estimate->tax ?? $estimateItem['tax'] ?? 0) * $exchange_rate;
            $estimateItem['base_total'] = ($estimateItem['total'] ?? 0) * $exchange_rate;

            $taxes = $estimateItem['taxes'] ?? [];
            $customFields = $estimateItem['custom_fields'] ?? [];
            $itemPayload = InvoiceItem::filterItemPayload($estimateItem);
            $item = $estimate->items()->create($itemPayload);

            if (! empty($taxes)) {
                foreach ($taxes as $tax) {
                    if (gettype($tax['amount']) !== 'NULL') {
                        unset($tax['collective_tax']);
                        $tax['company_id'] = $companyId;
                        $item->taxes()->create($tax);
                    }
                }
            }

            if (! empty($customFields)) {
                $item->addCustomFields($customFields);
            }
        }
    }

    public static function createTaxes(self $estimate, array|Request $taxes, float|int|null $exchange_rate = 1.0, ?string $companyId = null): void
    {
        $estimateTaxes = $taxes instanceof Request ? $taxes->taxes : $taxes;
        $companyId = $companyId ?? ($taxes instanceof Request ? $taxes->header('company') : $estimate->company_id);
        $exchange_rate = (float) ($exchange_rate ?? $estimate->exchange_rate ?? 1.0);

        foreach ($estimateTaxes as $tax) {
            if (gettype($tax['amount']) !== 'NULL') {
                $tax['company_id'] = $companyId;
                $tax['exchange_rate'] = $exchange_rate;
                $tax['base_amount'] = $tax['amount'] * $exchange_rate;
                $tax['currency_id'] = $estimate->currency_id;

                $estimate->taxes()->create($tax);
            }
        }
    }

    public function sendEstimateData(array $data): array
    {
        $data['estimate'] = $this->toArray();
        $data['user'] = $this->customer->toArray();
        $data['company'] = $this->company->toArray();
        $data['body'] = $this->getEmailBody($data['body']);
        $data['attach']['data'] = ($this->getEmailAttachmentSetting()) ? $this->getPDFData() : null;

        return $data;
    }

    public function send(array $data): array
    {
        $data = $this->sendEstimateData($data);

        if ($this->status == Estimate::STATUS_DRAFT) {
            $this->status = Estimate::STATUS_SENT;
            $this->save();
        }

        Mail::to($data['to'])->send(new SendEstimateMail($data));

        return [
            'success' => true,
            'type' => 'send',
        ];
    }

    public function getPDFData(): View|\Barryvdh\DomPDF\PDF
    {
        $this->loadMissing([
            'items.taxes',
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

        $estimateTemplate = self::find($this->id)->template_name;

        $company = Company::find($this->company_id);
        $locale = CompanySetting::getSetting('language', $company->id);
        $customFields = CustomField::where('model_type', 'Item')->get();

        App::setLocale($locale);

        $logo = request()->has('preview') ? $company->logo : $company->logo_path;

        view()->share([
            'estimate' => $this,
            'customFields' => $customFields,
            'logo' => $logo ?? null,
            'company_address' => $this->getCompanyAddress(),
            'shipping_address' => $this->getCustomerShippingAddress(),
            'billing_address' => $this->getCustomerBillingAddress(),
            'notes' => $this->getNotes(),
            'taxes' => $taxes,
        ]);

        if (request()->has('preview')) {
            return view('app.pdf.estimate.'.$estimateTemplate);
        }

        return PDF::loadView('app.pdf.estimate.'.$estimateTemplate);
    }

    public function getCompanyAddress(): string|false
    {
        if ($this->company && (! $this->company->address()->exists())) {
            return false;
        }

        $format = CompanySetting::getSetting('estimate_company_address_format', $this->company_id);

        return $this->getFormattedString($format);
    }

    public function getCustomerShippingAddress(): string|false
    {
        if ($this->customer && (! $this->customer->shippingAddress()->exists())) {
            return false;
        }

        $format = CompanySetting::getSetting('estimate_shipping_address_format', $this->company_id);

        return $this->getFormattedString($format);
    }

    public function getCustomerBillingAddress(): string|false
    {
        if ($this->customer && (! $this->customer->billingAddress()->exists())) {
            return false;
        }

        $format = CompanySetting::getSetting('estimate_billing_address_format', $this->company_id);

        return $this->getFormattedString($format);
    }

    public function getNotes(): string
    {
        return $this->getFormattedString($this->notes);
    }

    public function getEmailAttachmentSetting(): bool
    {
        $estimateAsAttachment = CompanySetting::getSetting('estimate_email_attachment', $this->company_id);

        if ($estimateAsAttachment == 'NO') {
            return false;
        }

        return true;
    }

    public function getEmailBody(?string $body): string
    {
        $values = array_merge($this->getFieldsArray(), $this->getExtraFields());

        $body = strtr($body ?? '', $values);

        return preg_replace('/{(.*?)}/', '', $body);
    }

    public function getExtraFields(): array
    {
        return [
            '{ESTIMATE_DATE}' => $this->formattedEstimateDate,
            '{ESTIMATE_EXPIRY_DATE}' => $this->formattedExpiryDate,
            '{ESTIMATE_NUMBER}' => $this->estimate_number,
            '{ESTIMATE_REF_NUMBER}' => $this->reference_number,
        ];
    }

    public static function estimateTemplates(): array
    {
        $templates = Storage::disk('views')->files('/app/pdf/estimate');
        $estimateTemplates = [];

        foreach ($templates as $key => $template) {
            $templateName = Str::before(basename($template), '.blade.php');
            $estimateTemplates[$key]['name'] = $templateName;
            $estimateTemplates[$key]['path'] = vite_asset('/img/PDF/'.$templateName.'.png');
        }

        return $estimateTemplates;
    }

    public function getInvoiceTemplateName(): string
    {
        $templateName = Str::replace('estimate', 'invoice', $this->template_name);

        $name = [];

        foreach (Invoice::invoiceTemplates() as $template) {
            $name[] = $template['name'];
        }

        if (in_array($templateName, $name) == false) {
            $templateName = 'invoice1';
        }

        return $templateName;
    }

    public function checkForEstimateConvertAction(): bool
    {
        $convertEstimateAction = CompanySetting::getSetting(
            'estimate_convert_action',
            $this->company_id
        );

        if ($convertEstimateAction === 'delete_estimate') {
            $this->delete();
        }

        if ($convertEstimateAction === 'mark_estimate_as_accepted') {
            $this->status = self::STATUS_ACCEPTED;
            $this->save();
        }

        return true;
    }
}
