<?php

namespace App\Models;

use App\Notifications\MailResetPasswordNotification;
use App\Traits\HasCustomFieldsTrait;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\HasApiTokens;
use Silber\Bouncer\BouncerFacade;
use Silber\Bouncer\Database\HasRolesAndAbilities;
use Silber\Bouncer\Database\Role;
use Spatie\MediaLibrary\HasMedia;
use Spatie\MediaLibrary\InteractsWithMedia;

class User extends Authenticatable implements HasMedia
{
    use HasApiTokens;
    use Notifiable;
    use InteractsWithMedia;
    use HasCustomFieldsTrait;
    use HasFactory;
    use HasRolesAndAbilities;

    /**
     * The attributes that are mass assignable.
     *
     * @var array
     */
    protected $guarded = [
        'id'
    ];

    /**
     * The attributes that should be hidden for arrays.
     *
     * @var array
     */
    protected $hidden = [
        'password',
        'remember_token',
    ];

    protected $with = [
        'currency',
    ];

    protected $appends = [
        'formattedCreatedAt',
        'avatar',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'phone_verified_at' => 'datetime',
        ];
    }

    /**
     * Find the user instance for the given username.
     *
     * @param  string  $username
     * @return \App\User
     */
    public function findForPassport($username)
    {
        return $this->where('email', $username)->first();
    }

    public function setPasswordAttribute($value)
    {
        if ($value != null) {
            $this->attributes['password'] = bcrypt($value);
        }
    }

    public function isSuperAdminOrAdmin(): bool
    {
        return ($this->role == 'super admin') || ($this->role == 'admin');
    }

    public function getFormattedCreatedAtAttribute($value)
    {
        return $this->formatCreatedAt();
    }

    public function formatCreatedAt(int|string|null $companyId = null): string
    {
        $dateFormat = $companyId
            ? CompanySetting::getSetting('carbon_date_format', $companyId)
            : config('app.date_format', 'Y-m-d');

        if (empty($dateFormat)) {
            $dateFormat = config('app.date_format', 'Y-m-d');
        }

        return Carbon::parse($this->created_at)->format($dateFormat);
    }

    public function getRolesAttribute(): \Illuminate\Support\Collection
    {
        return Role::withoutGlobalScopes()
            ->join('assigned_roles', 'roles.id', '=', 'assigned_roles.role_id')
            ->where('assigned_roles.entity_id', $this->id)
            ->where('assigned_roles.entity_type', $this->getMorphClass())
            ->select('roles.*', 'assigned_roles.scope as scope')
            ->get();
    }

    public function estimates(): HasMany
    {
        return $this->hasMany(Estimate::class, 'creator_id');
    }

    public function customers(): HasMany
    {
        return $this->hasMany(Customer::class, 'creator_id');
    }

    public function recurringInvoices(): HasMany
    {
        return $this->hasMany(RecurringInvoice::class, 'creator_id');
    }

    public function currency(): BelongsTo
    {
        return $this->belongsTo(Currency::class, 'currency_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(self::class, 'creator_id');
    }

    public function companies(): BelongsToMany
    {
        return $this->belongsToMany(Company::class, 'user_company', 'user_id', 'company_id');
    }

    public function scopeWhereCompany(Builder $query, int|string $company): Builder
    {
        return $query->whereHas('companies', function (Builder $query) use ($company) {
            $query->whereKey($company);
        });
    }

    public function expenses(): HasMany
    {
        return $this->hasMany(Expense::class, 'creator_id');
    }

    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class, 'creator_id');
    }

    public function invoices(): HasMany
    {
        return $this->hasMany(Invoice::class, 'creator_id');
    }

    public function items(): HasMany
    {
        return $this->hasMany(Item::class, 'creator_id');
    }

    public function settings(): HasMany
    {
        return $this->hasMany(UserSetting::class, 'user_id');
    }

    public function addresses(): HasMany
    {
        return $this->hasMany(Address::class);
    }

    public function billingAddress(): HasOne
    {
        return $this->hasOne(Address::class)->where('type', Address::BILLING_TYPE);
    }

    public function shippingAddress(): HasOne
    {
        return $this->hasOne(Address::class)->where('type', Address::SHIPPING_TYPE);
    }

    /**
     * Override the mail body for reset password notification mail.
     */
    public function sendPasswordResetNotification($token)
    {
        $this->notify(new MailResetPasswordNotification($token));
    }

    public function scopeWhereOrder($query, $orderByField, $orderBy)
    {
        $query->orderBy($orderByField, $orderBy);
    }

    public function scopeWhereSearch($query, $search)
    {
        foreach (explode(' ', $search) as $term) {
            $query->where(function ($query) use ($term) {
                $query->where('name', 'LIKE', '%'.$term.'%')
                    ->orWhere('email', 'LIKE', '%'.$term.'%')
                    ->orWhere('phone', 'LIKE', '%'.$term.'%');
            });
        }
    }

    public function scopeWhereContactName($query, $contactName)
    {
        return $query->where('contact_name', 'LIKE', '%'.$contactName.'%');
    }

    public function scopeWhereDisplayName($query, $displayName)
    {
        return $query->where('name', 'LIKE', '%'.$displayName.'%');
    }

    public function scopeWherePhone($query, $phone)
    {
        return $query->where('phone', 'LIKE', '%'.$phone.'%');
    }

    public function scopeWhereEmail($query, $email)
    {
        return $query->where('email', 'LIKE', '%'.$email.'%');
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

        if ($filters->get('search')) {
            $query->whereSearch($filters->get('search'));
        }

        if ($filters->get('display_name')) {
            $query->whereDisplayName($filters->get('display_name'));
        }

        if ($filters->get('email')) {
            $query->whereEmail($filters->get('email'));
        }

        if ($filters->get('phone')) {
            $query->wherePhone($filters->get('phone'));
        }

        if ($filters->get('orderByField') || $filters->get('orderBy')) {
            $field = $filters->get('orderByField') ? $filters->get('orderByField') : 'name';
            $orderBy = $filters->get('orderBy') ? $filters->get('orderBy') : 'asc';
            $query->whereOrder($field, $orderBy);
        }
    }

    public function scopeWhereSuperAdmin($query)
    {
        $query->orWhere('role', 'super admin');
    }

    public function scopeApplyInvoiceFilters($query, array $filters)
    {
        $filters = collect($filters);

        if ($filters->get('from_date') && $filters->get('to_date')) {
            $start = Carbon::createFromFormat('Y-m-d', $filters->get('from_date'));
            $end = Carbon::createFromFormat('Y-m-d', $filters->get('to_date'));
            $query->invoicesBetween($start, $end);
        }
    }

    public function scopeInvoicesBetween($query, $start, $end)
    {
        $query->whereHas('invoices', function ($query) use ($start, $end) {
            $query->whereBetween(
                'invoice_date',
                [$start->format('Y-m-d'), $end->format('Y-m-d')]
            );
        });
    }

    public function getAvatarAttribute()
    {
        $avatar = $this->getMedia('admin_avatar')->first();

        if ($avatar) {
            return  asset($avatar->getUrl());
        }

        return 0;
    }

    public function setSettings($settings)
    {
        foreach ($settings as $key => $value) {
            $this->settings()->updateOrCreate(
                [
                    'key' => $key,
                ],
                [
                    'key' => $key,
                    'value' => $value,
                ]
            );
        }
    }

    public function hasCompany($company_id): bool
    {
        if (! is_numeric($company_id)) {
            return false;
        }

        $companies = array_map('strval', $this->companies()->pluck('company_id')->toArray());

        return in_array((string) $company_id, $companies, true);
    }

    public function getAllSettings()
    {
        return $this->settings()->get()->mapWithKeys(function ($item) {
            return [$item['key'] => $item['value']];
        });
    }

    public function getSettings($settings)
    {
        return $this->settings()->whereIn('key', $settings)->get()->mapWithKeys(function ($item) {
            return [$item['key'] => $item['value']];
        });
    }

    public function isOwner(): bool
    {
        if (! Schema::hasColumn('companies', 'owner_id')) {
            return $this->role == 'super admin' || $this->role == 'admin';
        }

        return $this->companies()->where('owner_id', $this->id)->exists();
    }

    public function isSuperAdmin(): bool
    {
        return $this->role === 'super admin';
    }

    /**
     * Whether the current request was authenticated with a persistent API token rather than
     * a browser session. One owner for that question: testing for a bearer header instead
     * would report the transport, not the resolved credential.
     */
    public function isTokenAuthenticated(): bool
    {
        return $this->currentAccessToken() instanceof PersonalAccessToken;
    }

    /**
     * The company a token is pinned to, or null for a session request or a legacy token
     * issued before pinning. Unlike the company header, this cannot be set by the caller.
     */
    public function tokenCompanyId(): int|null
    {
        $token = $this->currentAccessToken();

        if (! $token instanceof PersonalAccessToken || ! is_numeric($token->company_id)) {
            return null;
        }

        return (int) $token->company_id;
    }

    public function isOwnerForCompany(int|string|null $companyId): bool
    {
        if (! Schema::hasColumn('companies', 'owner_id')) {
            return $this->role == 'super admin' || $this->role == 'admin';
        }

        return $companyId !== null
            && $this->companies()
                ->whereKey($companyId)
                ->where('owner_id', $this->id)
                ->exists();
    }

    public static function createFromPayload(array $payload, iterable $companies, int|string $companyId): self
    {
        $user = self::create($payload);

        $user->setSettings([
            'language' => CompanySetting::getSetting('language', $companyId),
        ]);

        $companies = collect($companies);
        $user->companies()->sync($companies->pluck('id'));

        foreach ($companies as $company) {
            BouncerFacade::scope()->to($company['id']);

            BouncerFacade::sync($user)->roles([$company['role']]);
        }

        return $user;
    }

    public function updateFromPayload(array $payload, iterable $companies): self
    {
        $this->update($payload);

        $companies = collect($companies);
        $this->companies()->sync($companies->pluck('id'));

        foreach ($companies as $company) {
            BouncerFacade::scope()->to($company['id']);

            BouncerFacade::sync($this)->roles([$company['role']]);
        }

        return $this;
    }

    public function checkAccess(array|object $data, int|string|null $companyId = null): bool
    {
        $attributes = is_array($data) ? $data : (array) ($data->data ?? []);

        if ((bool) ($attributes['super_admin_only'] ?? false)) {
            return $this->isSuperAdmin();
        }

        if ($companyId !== null ? $this->isOwnerForCompany($companyId) : $this->isOwner()) {
            return true;
        }

        $ownerOnly = (bool) ($attributes['owner_only'] ?? false);
        $ability = $attributes['ability'] ?? '';
        $model = $attributes['model'] ?? '';

        if ((! $ownerOnly) && empty($ability)) {
            return true;
        }

        if ((! $ownerOnly) && (! empty($ability)) && (! empty($model)) && $this->can($ability, $model)) {
            return true;
        }

        if ((! $ownerOnly) && (! empty($ability)) && $this->can($ability)) {
            return true;
        }

        return false;
    }

    public static function deleteUsers(array $ids): bool
    {
        foreach ($ids as $id) {
            $user = self::find($id);

            if ($user->invoices()->exists()) {
                $invoiceTargets = Invoice::detailCacheTargetsForInvoices(
                    $user->invoices()->get(['id', 'company_id'])
                );

                $user->invoices()->update(['creator_id' => null]);
                Invoice::flushDetailCacheTargetsAfterCommit($invoiceTargets);
            }

            if ($user->estimates()->exists()) {
                $user->estimates()->update(['creator_id' => null]);
            }

            if ($user->customers()->exists()) {
                $user->customers()->update(['creator_id' => null]);
            }

            if ($user->recurringInvoices()->exists()) {
                $user->recurringInvoices()->update(['creator_id' => null]);
            }

            if ($user->expenses()->exists()) {
                $user->expenses()->update(['creator_id' => null]);
            }

            if ($user->payments()->exists()) {
                $paymentTargets = $user->payments()
                    ->get(['id', 'company_id'])
                    ->map(static fn (Payment $payment): array => [
                        'entity' => 'payment',
                        'company_id' => $payment->company_id,
                        'id' => $payment->id,
                    ])
                    ->all();

                $user->payments()->update(['creator_id' => null]);
                Payment::flushDetailCacheTargetsAfterCommit($paymentTargets);
            }

            if ($user->items()->exists()) {
                $user->items()->update(['creator_id' => null]);
            }

            if ($user->settings()->exists()) {
                $user->settings()->delete();
            }

            $user->delete();
        }

        return true;
    }
}
