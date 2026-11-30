<?php

namespace App\Models;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Vinkla\Hashids\Facades\Hashids;

class EmailLog extends Model
{
    use HasFactory;

    protected $guarded = ['id'];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'revoked_at' => 'datetime',
            'sent_at' => 'datetime',
            'failed_at' => 'datetime',
        ];
    }

    public static function createPending(
        string $mailableType,
        int|string $mailableId,
        array $data
    ): self {
        $log = self::create([
            'from' => $data['from'],
            'to' => $data['to'],
            'subject' => $data['subject'],
            'body' => $data['body'],
            'mailable_type' => $mailableType,
            'mailable_id' => $mailableId,
            'status' => 'pending',
        ]);
        $log->token = Hashids::connection(self::class)->encode($log->id);
        $log->save();

        return $log;
    }

    public function markSent(): self
    {
        $this->update([
            'status' => 'sent',
            'sent_at' => now(),
            'failed_at' => null,
            'failure_message' => null,
        ]);

        return $this;
    }

    public function markFailed(\Throwable $exception): self
    {
        $this->update([
            'status' => 'failed',
            'failed_at' => now(),
            'failure_message' => mb_substr($exception->getMessage(), 0, 65535),
        ]);

        return $this;
    }

    public function mailable(): MorphTo
    {
        return $this->morphTo();
    }

    public function hasMailableType(string $type): bool
    {
        return $this->mailable_type === $type;
    }

    public function isExpired(): bool
    {
        if ($this->revoked_at !== null) {
            return true;
        }

        $mailable = $this->mailable;
        if (! $mailable) {
            return true;
        }

        $companyId = $mailable->company_id;
        $linkexpiryDays = CompanySetting::getSetting('link_expiry_days', $companyId);
        $checkExpiryLinks = CompanySetting::getSetting('automatically_expire_public_links', $companyId);

        if ($checkExpiryLinks === 'YES') {
            $days = (int) ($linkexpiryDays ?: 7);
            $expiryDate = $this->created_at->copy()->addDays($days);
            if (Carbon::now()->isAfter($expiryDate)) {
                return true;
            }
        }

        return false;
    }

    public function validMailable(string $expectedClass)
    {
        if ($this->revoked_at !== null) {
            return null;
        }

        if (! $this->hasMailableType($expectedClass)) {
            return null;
        }

        $mailable = $this->mailable;
        if (! $mailable) {
            return null;
        }

        if ($this->isExpired()) {
            return null;
        }

        $headerCompany = request()->header('company');
        if ($headerCompany && (int) $mailable->company_id !== (int) $headerCompany) {
            return null;
        }

        return $mailable;
    }

    public function revoke(): self
    {
        $this->update(['revoked_at' => now()]);

        return $this;
    }
}
