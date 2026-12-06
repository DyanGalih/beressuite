<?php

namespace App\Actions\Estimate;

use App\Actions\Action;
use App\Data\Estimate\EstimateData;
use App\Models\CompanySetting;
use App\Models\Estimate;
use App\Models\ExchangeRateLog;
use App\Models\InvoiceItem;
use App\Models\Tax;
use App\Services\SerialNumberFormatter;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Vinkla\Hashids\Facades\Hashids;

class CreateEstimate implements Action
{
    public function __invoke(
        array|EstimateData $data,
        mixed $items = [],
        array $taxes = [],
        iterable|object|null $customFields = null
    ): Estimate {
        if ($data instanceof EstimateData) {
            $companyId = is_scalar($items) ? $items : ($data->rawPayload['company_id'] ?? null);
            $payload = Arr::except($data->rawPayload, [
                'customFields',
                'estimateSend',
                'subject',
                'use_custom_number',
                'body',
            ]);
            $payload['estimate_number'] = $data->estimate_number;

            return $this->persist(
                $payload,
                $data->items,
                $data->taxes ?? [],
                $data->customFields,
                $companyId,
                (bool) $data->estimateSend,
                $data->useCustomNumber
            );
        }

        $estimateItems = $data['items'] ?? (is_array($items) ? $items : []);
        $estimateTaxes = $data['taxes'] ?? $taxes;
        $customFields ??= $data['customFields'] ?? null;
        $useCustomNumber = (bool) ($data['use_custom_number'] ?? false);

        return $this->persist(
            Arr::except($data, [
                'items',
                'taxes',
                'customFields',
                'estimateSend',
                'use_custom_number',
                'subject',
                'body',
            ]),
            $estimateItems,
            $estimateTaxes,
            $customFields,
            $data['company_id'] ?? null,
            (bool) ($data['estimateSend'] ?? false),
            $useCustomNumber
        );
    }

    private function persist(
        array $payload,
        iterable $items,
        iterable $taxes,
        iterable|object|null $customFields,
        int|string|null $companyId,
        bool $send,
        bool $useCustomNumber
    ): Estimate {
        if ($customFields) {
            $estimateModel = new Estimate();
            $estimateModel->company_id = $companyId ?? $payload['company_id'] ?? null;
            $estimateModel->validateCustomFields($customFields);
        }

        return DB::transaction(function () use ($payload, $items, $taxes, $customFields, $companyId, $send, $useCustomNumber): Estimate {
            if ($companyId !== null) {
                $payload['company_id'] = $companyId;
            }

            if ($send) {
                $payload['status'] = Estimate::STATUS_SENT;
            }

            $estimateModel = new Estimate();
            $serial = (new SerialNumberFormatter())
                ->setModel($estimateModel)
                ->setCompany($payload['company_id'] ?? null)
                ->setCustomer($payload['customer_id'] ?? null)
                ->setNextNumbers();

            if ($useCustomNumber) {
                $estimateNumber = $payload['estimate_number'] ?? null;

                if ($estimateNumber === null || $estimateNumber === '') {
                    throw ValidationException::withMessages([
                        'estimate_number' => ['The estimate number field is required.'],
                    ]);
                }

                if (Estimate::whereCompany($payload['company_id'])
                    ->where('estimate_number', $estimateNumber)
                    ->exists()) {
                    throw ValidationException::withMessages([
                        'estimate_number' => ['The estimate number has already been taken.'],
                    ]);
                }
            } else {
                $payload['estimate_number'] = $serial->getNextNumber();
            }

            $payload['sequence_number'] = $serial->nextSequenceNumber;
            $payload['customer_sequence_number'] = $serial->nextCustomerSequenceNumber;
            $estimate = Estimate::create($payload);
            $estimate->unique_hash = Hashids::connection(Estimate::class)->encode($estimate->id);
            $estimate->save();

            $companyId ??= $estimate->company_id;
            $companyCurrency = CompanySetting::getSetting('currency', $companyId);
            if ((string) ($payload['currency_id'] ?? $estimate->currency_id) !== (string) $companyCurrency) {
                ExchangeRateLog::addExchangeRateLog($estimate);
            }

            self::createItems($estimate, $items);
            self::createTaxes($estimate, $taxes);

            if ($customFields) {
                $estimate->addCustomFields($customFields);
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

    public static function createItems(
        Estimate $estimate,
        iterable $estimateItems,
        float|int|null $exchangeRate = null
    ): void {
        $exchangeRate = (float) ($exchangeRate ?? $estimate->exchange_rate ?? 1);

        foreach ($estimateItems as $estimateItem) {
            $estimateItem = (array) $estimateItem;
            $taxes = $estimateItem['taxes'] ?? [];
            $customFields = $estimateItem['custom_fields'] ?? [];

            $attributes = Arr::except($estimateItem, [
                'id',
                'invoice_id',
                'estimate_id',
                'recurring_invoice_id',
                'taxes',
                'custom_fields',
            ]);
            $attributes = InvoiceItem::filterItemPayload($attributes);
            $attributes['company_id'] = $estimate->company_id;
            $attributes['exchange_rate'] = $exchangeRate;
            $attributes['base_price'] = ($attributes['price'] ?? 0) * $exchangeRate;
            $attributes['base_discount_val'] = ($attributes['discount_val'] ?? 0) * $exchangeRate;
            $attributes['base_tax'] = ($attributes['tax'] ?? 0) * $exchangeRate;
            $attributes['base_total'] = ($attributes['total'] ?? 0) * $exchangeRate;

            $item = $estimate->items()->create($attributes);

            foreach ($taxes as $tax) {
                $tax = (array) $tax;
                if (($tax['amount'] ?? null) === null) {
                    continue;
                }

                $tax = Arr::except($tax, [
                    'id',
                    'invoice_id',
                    'estimate_id',
                    'invoice_item_id',
                    'estimate_item_id',
                    'recurring_invoice_id',
                ]);
                $tax = Tax::filterTaxPayload($tax);
                $tax['company_id'] = $estimate->company_id;
                $tax['exchange_rate'] = $exchangeRate;
                $tax['base_amount'] = $tax['amount'] * $exchangeRate;
                $tax['currency_id'] = $estimate->currency_id;
                $item->taxes()->create($tax);
            }

            if ($customFields) {
                $item->addCustomFields($customFields);
            }
        }
    }

    public static function createTaxes(
        Estimate $estimate,
        iterable $taxes,
        float|int|null $exchangeRate = null
    ): void {
        $exchangeRate = (float) ($exchangeRate ?? $estimate->exchange_rate ?? 1);

        foreach ($taxes as $tax) {
            $tax = (array) $tax;
            if (($tax['amount'] ?? null) === null) {
                continue;
            }

            $attributes = Arr::except($tax, [
                'id',
                'invoice_id',
                'estimate_id',
                'invoice_item_id',
                'estimate_item_id',
                'recurring_invoice_id',
            ]);
            $attributes = Tax::filterTaxPayload($attributes);
            $attributes['company_id'] = $estimate->company_id;
            $attributes['exchange_rate'] = $exchangeRate;
            $attributes['base_amount'] = $attributes['amount'] * $exchangeRate;
            $attributes['currency_id'] = $estimate->currency_id;
            $estimate->taxes()->create($attributes);
        }
    }
}
