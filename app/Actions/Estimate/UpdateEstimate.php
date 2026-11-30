<?php

namespace App\Actions\Estimate;

use App\Actions\Action;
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
        array $data,
        array $items = [],
        array $taxes = [],
        iterable|object|null $customFields = null
    ): Estimate {
        $items = $data['items'] ?? $items;
        $taxes = $data['taxes'] ?? $taxes;
        $customFields ??= $data['customFields'] ?? null;

        return DB::transaction(function () use ($estimate, $data, $items, $taxes, $customFields): Estimate {
            $estimate = Estimate::whereCompany($estimate->company_id)
                ->lockForUpdate()
                ->findOrFail($estimate->id);
            $customerId = $data['customer_id'] ?? $estimate->customer_id;

            $serial = (new SerialNumberFormatter())
                ->setModel($estimate)
                ->setCompany($estimate->company_id)
                ->setCustomer($customerId)
                ->setModelObject($estimate->id)
                ->setNextNumbers();

            $data['customer_sequence_number'] = $serial->nextCustomerSequenceNumber;
            $estimate->update(Arr::except($data, [
                'items',
                'taxes',
                'customFields',
                'estimateSend',
                'subject',
                'body',
            ]));

            if ((string) $estimate->currency_id !== (string) CompanySetting::getSetting('currency', $estimate->company_id)) {
                ExchangeRateLog::addExchangeRateLog($estimate);
            }

            foreach ($estimate->items()->with('fields')->get() as $item) {
                $item->fields()->delete();
            }
            $estimate->items()->delete();
            $estimate->taxes()->delete();

            CreateEstimate::createItems($estimate, $items);
            CreateEstimate::createTaxes($estimate, $taxes);

            if ($customFields) {
                $estimate->updateCustomFields($customFields);
            }

            return Estimate::with([
                'items.taxes',
                'items.fields',
                'items.fields.customField',
                'customer',
                'taxes',
            ])->findOrFail($estimate->id);
        });
    }
}
