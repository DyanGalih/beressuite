<?php

namespace App\Traits;

trait FinancialAuditable
{
    public function financialTransformAudit(array $data): array
    {
        if ($this->company_id !== null) {
            $tags = array_filter(explode(',', (string) ($data['tags'] ?? '')));
            $tags[] = 'company:'.$this->company_id;
            $data['tags'] = implode(',', array_unique($tags));
        }

        foreach (['old_values', 'new_values'] as $valuesKey) {
            if (isset($data[$valuesKey]) && is_array($data[$valuesKey])) {
                $data[$valuesKey] = $this->redactAuditValues($data[$valuesKey]);
            }
        }

        return $data;
    }

    private function redactAuditValues(array $values): array
    {
        foreach ($values as $key => $value) {
            $normalizedKey = strtolower((string) $key);
            if (preg_match('/password|secret|token|credential|access_key|api_key|^body$|document|^notes$|^content$|^html$/', $normalizedKey)) {
                $values[$key] = '[REDACTED]';

                continue;
            }

            if (is_array($value)) {
                $values[$key] = $this->redactAuditValues($value);
            }
        }

        return $values;
    }
}
