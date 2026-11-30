<?php

namespace App\Actions\Expense;

use App\Actions\Action;
use App\Data\Expense\ExpenseData;
use App\Models\CompanySetting;
use App\Models\ExchangeRateLog;
use App\Models\Expense;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;

class CreateExpense implements Action
{
    public function __invoke(
        array|ExpenseData $data,
        mixed $receipt = null,
        int|string|null $companyId = null,
        iterable|object|null $customFields = null
    ): Expense {
        if ($data instanceof ExpenseData) {
            $companyId ??= $data->rawPayload['company_id'] ?? null;
            $customFields ??= $data->customFields;
            $payload = $data->rawPayload;

            if (empty($payload)) {
                $exchangeRate = $data->exchange_rate ?? 1;
                $payload = [
                    'company_id' => $companyId,
                    'expense_category_id' => $data->expense_category_id,
                    'amount' => $data->amount,
                    'expense_date' => $data->expense_date,
                    'notes' => $data->notes,
                    'customer_id' => $data->customer_id,
                    'payment_method_id' => $data->payment_method_id,
                    'exchange_rate' => $exchangeRate,
                    'currency_id' => $data->currency_id,
                    'base_amount' => $data->amount * $exchangeRate,
                ];
            }
        } else {
            $customFields ??= $data['customFields'] ?? null;
            $payload = Arr::except($data, ['customFields']);
        }

        return DB::transaction(function () use ($payload, $receipt, $companyId, $customFields): Expense {
            if ($companyId !== null && empty($payload['company_id'])) {
                $payload['company_id'] = $companyId;
            }

            $expense = Expense::create($payload);
            $companyId ??= $expense->company_id;
            $companyCurrency = CompanySetting::getSetting('currency', $companyId);

            if ((string) ($payload['currency_id'] ?? $expense->currency_id) !== (string) $companyCurrency) {
                ExchangeRateLog::addExchangeRateLog($expense);
            }

            if ($receipt) {
                $expense->addMedia($receipt)->toMediaCollection('receipts');
            }

            if ($customFields) {
                $customFields = is_string($customFields) ? json_decode($customFields) : $customFields;
                $expense->addCustomFields($customFields);
            }

            return $expense;
        });
    }
}
