<?php

namespace App\Console\Commands;

use App\Models\CustomField;
use App\Models\CustomFieldValue;
use App\Models\InvoiceItem;
use Illuminate\Console\Command;
use Throwable;

class AuditLegacyCustomFields extends Command
{
    protected $signature = 'custom-fields:audit-legacy
                            {--repair : Remap each poisoned row to the same-named field in the owning company, deleting unmatched rows}
                            {--delete : Delete every reported poisoned row}
                            {--force : Skip the interactive confirmation (tests only)}';

    protected $description = 'Report and optionally clean custom_field_values rows whose custom field belongs to another company';

    public function handle(): int
    {
        if ($this->option('repair') && $this->option('delete')) {
            $this->error('Choose either --repair or --delete, not both.');

            return self::FAILURE;
        }

        $poisoned = $this->poisonedRows();

        if ($poisoned->isEmpty()) {
            $this->info('No poisoned custom field values found.');

            return self::SUCCESS;
        }

        $this->table(
            ['Value', 'Owning entity', 'Owning company', 'Field', 'Field company'],
            $poisoned->map(fn (array $row) => [
                $row['value']->id,
                $row['value']->custom_field_valuable_type.'#'.$row['value']->custom_field_valuable_id,
                $row['owner_company_id'],
                $row['value']->custom_field_id.' '.($row['field']->name ?? '?'),
                $row['field']->company_id,
            ])->all()
        );

        $this->warn($poisoned->count().' poisoned row(s) found. No changes made.');

        if (! $this->option('repair') && ! $this->option('delete')) {
            $this->line('Re-run with --repair or --delete after approving this set.');

            return self::SUCCESS;
        }

        if (! $this->option('force') && ! $this->confirm("Apply cleanup to {$poisoned->count()} row(s)? This cannot be undone.")) {
            $this->warn('Cleanup aborted; no changes made.');

            return self::SUCCESS;
        }

        $repaired = 0;
        $deleted = 0;
        $ambiguous = 0;
        $conflicted = 0;

        foreach ($poisoned as $row) {
            $value = $row['value'];
            $owner = $value->customFieldValuable;

            if ($this->option('repair')) {
                $compatible = CustomField::where('company_id', $row['owner_company_id'])
                    ->where('name', $row['field']->name)
                    ->where('model_type', $row['field']->model_type)
                    ->where('type', $row['field']->type)
                    ->get();

                if ($compatible->count() === 1) {
                    $replacement = $compatible->first();
                    $destinationExists = CustomFieldValue::where('custom_field_valuable_type', $value->custom_field_valuable_type)
                        ->where('custom_field_valuable_id', $value->custom_field_valuable_id)
                        ->where('custom_field_id', $replacement->id)
                        ->exists();

                    if ($destinationExists) {
                        $conflicted++;

                        continue;
                    }

                    $value->custom_field_id = $replacement->id;
                    $value->company_id = $row['owner_company_id'];
                    $value->save();
                    $this->flushOwnerCaches($owner);
                    $repaired++;

                    continue;
                }

                if ($compatible->count() > 1) {
                    $ambiguous++;

                    continue;
                }
            }

            $value->delete();
            $this->flushOwnerCaches($owner);
            $deleted++;
        }

        $this->info("Repaired {$repaired} row(s); deleted {$deleted} row(s); left {$ambiguous} ambiguous and {$conflicted} conflicting row(s) untouched.");

        return self::SUCCESS;
    }

    /**
     * Flush whatever detail-cache API the owning model supports. Invoice and
     * Payment use the shared trait; Customer exposes a plural variant; other
     * custom-field owners (Estimate, Expense) keep no detail cache.
     */
    private function flushOwnerCaches(mixed $owner): void
    {
        if ($owner === null) {
            return;
        }

        // Invoice items are embedded in their parent invoice's cached detail payload.
        if ($owner instanceof InvoiceItem) {
            $owner->invoice?->flushDetailCacheAfterCommit();

            return;
        }

        if (method_exists($owner, 'flushDetailCacheAfterCommit')) {
            $owner->flushDetailCacheAfterCommit();
        } elseif (method_exists($owner, 'flushDetailCachesAfterCommit')) {
            $owner->flushDetailCachesAfterCommit($owner->company_id ?? null);
        }
    }

    /**
     * Detect values whose custom field belongs to a different company than the
     * entity the value is attached to. The value's own company_id is not trusted
     * here because the pre-fix trait stamped the foreign field's company on it.
     *
     * @return \Illuminate\Support\Collection<int, array{value: CustomFieldValue, field: CustomField, owner_company_id: int}>
     */
    private function poisonedRows(): \Illuminate\Support\Collection
    {
        $poisoned = collect();

        CustomFieldValue::query()
            ->with(['customField', 'customFieldValuable'])
            ->chunkById(500, function ($values) use ($poisoned): void {
                foreach ($values as $value) {
                    try {
                        $ownerCompanyId = $value->customFieldValuable?->company_id;
                    } catch (Throwable) {
                        continue;
                    }

                    $field = $value->customField;

                    if ($field === null || $ownerCompanyId === null) {
                        continue;
                    }

                    if ((int) $field->company_id !== (int) $ownerCompanyId) {
                        $poisoned->push([
                            'value' => $value,
                            'field' => $field,
                            'owner_company_id' => (int) $ownerCompanyId,
                        ]);
                    }
                }
            });

        return $poisoned;
    }
}
