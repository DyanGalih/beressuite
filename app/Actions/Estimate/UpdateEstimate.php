<?php

namespace App\Actions\Estimate;

use App\Actions\Action;
use App\Data\Estimate\EstimateData;
use App\Models\CompanySetting;
use App\Models\Estimate;
use App\Models\ExchangeRateLog;
use App\Services\SerialNumberFormatter;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;

class UpdateEstimate implements Action
{
    public function __invoke(
        Estimate $estimate,
        array|EstimateData $data,
        mixed $items = null,
        mixed $taxes = null,
        iterable|object|null $customFields = null
    ): Estimate {
        if ($data instanceof EstimateData) {
            $companyId = is_scalar($items) ? $items : $estimate->company_id;
            $estimateItems = $data->items;
            $estimateTaxes = $data->taxes ?? [];
            $customFields = $data->customFields;
            $payload = Arr::except($data->rawPayload, [
                'customFields',
                'estimateSend',
                'subject',
                'body',
            ]);
        } else {
            $companyId = $estimate->company_id;
            $estimateItems = is_array($items) ? $items : ($data['items'] ?? []);
            $estimateTaxes = is_array($taxes) ? $taxes : ($data['taxes'] ?? []);
            $customFields ??= $data['customFields'] ?? null;
            $payload = Arr::except($data, [
                'items',
                'taxes',
                'customFields',
                'estimateSend',
                'use_custom_number',
                'subject',
                'body',
            ]);
        }

        return DB::transaction(function () use ($estimate, $payload, $estimateItems, $estimateTaxes, $customFields, $companyId): Estimate {
            $estimate = Estimate::whereCompany($estimate->company_id)
                ->lockForUpdate()
                ->findOrFail($estimate->id);
            $customerId = $payload['customer_id'] ?? $estimate->customer_id;

            $serial = (new SerialNumberFormatter())
                ->setModel($estimate)
                ->setCompany($estimate->company_id)
                ->setCustomer($customerId)
                ->setModelObject($estimate->id)
                ->setNextNumbers();

            $payload['customer_sequence_number'] = $serial->nextCustomerSequenceNumber;
            $estimate->update($payload);

            $companyId ??= $estimate->company_id;
            $companyCurrency = CompanySetting::getSetting('currency', $companyId);
            if ((string) ($payload['currency_id'] ?? $estimate->currency_id) !== (string) $companyCurrency) {
                ExchangeRateLog::addExchangeRateLog($estimate);
            }

            foreach ($estimate->items()->with('fields')->get() as $item) {
                $item->fields()->delete();
            }
            $estimate->items()->delete();
            $estimate->taxes()->delete();

            CreateEstimate::createItems($estimate, $estimateItems);
            CreateEstimate::createTaxes($estimate, $estimateTaxes);

            if ($customFields) {
                $estimate->updateCustomFields($customFields);
            }

            return Estimate::with([
                'items',
                'items.taxes',
                'items.taxes.taxType',
                'items.fields',
                'items.fields.customField',
                'customer',
                'company',
                'taxes',
            ])->findOrFail($estimate->id);
        });
    }
}
