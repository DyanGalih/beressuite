<?php

namespace App\Traits;

use App\Models\CustomField;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Validation\ValidationException;

trait HasCustomFieldsTrait
{
    public function fields(): MorphMany
    {
        return $this->morphMany('App\Models\CustomFieldValue', 'custom_field_valuable');
    }

    protected static function booted()
    {
        static::deleting(function ($data) {
            if ($data->fields()->exists()) {
                $data->fields()->delete();
            }
        });
    }

    public function addCustomFields(iterable|object $customFields): void
    {
        if (is_object($customFields)) {
            $customFields = (array) $customFields;
        }

        foreach ($customFields as $field) {
            if (! is_array($field)) {
                $field = (array)$field;
            }
            $customField = $this->resolveOwnedCustomField($field);

            $customFieldValue = [
                'type' => $customField->type,
                'custom_field_id' => $customField->id,
                'company_id' => $customField->company_id,
                getCustomFieldValueKey($customField->type) => $field['value'],
            ];

            $this->fields()->create($customFieldValue);
        }
    }

    public function updateCustomFields(iterable|object $customFields): void
    {
        if (is_object($customFields)) {
            $customFields = (array) $customFields;
        }

        foreach ($customFields as $field) {
            if (! is_array($field)) {
                $field = (array)$field;
            }

            $customField = $this->resolveOwnedCustomField($field);
            $customFieldValue = $this->fields()->firstOrCreate([
                'custom_field_id' => $customField->id,
                'type' => $customField->type,
                'company_id' => $this->company_id,
            ]);

            $type = getCustomFieldValueKey($customField->type);
            $customFieldValue->$type = $field['value'];
            $customFieldValue->save();
        }
    }

    public function validateCustomFields(iterable|object $customFields): void
    {
        if (is_object($customFields)) {
            $customFields = (array) $customFields;
        }

        foreach ($customFields as $field) {
            if (! is_array($field)) {
                $field = (array) $field;
            }

            $this->resolveOwnedCustomField($field);
        }
    }

    /**
     * Single owner of the custom-field tenancy rule: an entry is accepted only when its
     * id resolves to a CustomField of this model's own company. Missing id, nonexistent
     * id, and foreign-company id all raise the SAME message, so the 422 never becomes a
     * cross-tenant field-existence oracle.
     *
     * ponytail: Ceiling — own-company entries lacking a `value` keep the prior behavior,
     * and pre-fix poisoned rows (foreign company_id stamped at addCustomFields) throw on
     * clone/generation replay until the detection+cleanup follow-up lands. Upgrade path:
     * Form Request rules for value shapes, plus the cleanup backlog entry.
     */
    private function resolveOwnedCustomField(array $field): CustomField
    {
        // Company constraint lives in the query (§5): a foreign row is never hydrated,
        // and missing/unknown/foreign ids all resolve to null → the same single message.
        $customField = isset($field['id'])
            ? CustomField::whereCompany((int) $this->company_id)->find((int) $field['id'])
            : null;

        if ($customField === null) {
            throw ValidationException::withMessages([
                'customFields' => 'The custom field does not belong to this company.',
            ]);
        }

        return $customField;
    }

    public function getCustomFieldBySlug(string $slug): mixed
    {
        return $this->fields()
            ->with('customField')
            ->whereHas('customField', function ($query) use ($slug) {
                $query->where('slug', $slug);
            })->first();
    }

    public function getCustomFieldValueBySlug(string $slug): mixed
    {
        $value = $this->getCustomFieldBySlug($slug);

        if ($value) {
            return $value->defaultAnswer;
        }

        return null;
    }
}
