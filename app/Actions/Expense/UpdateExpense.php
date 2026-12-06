<?php

namespace App\Actions\Expense;

use App\Actions\Action;
use App\Data\Expense\ExpenseData;
use App\Models\CompanySetting;
use App\Models\ExchangeRateLog;
use App\Models\Expense;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;

class UpdateExpense implements Action
{
    public function __invoke(
        Expense $expense,
        array|ExpenseData $data,
        mixed $receipt = null,
        bool $removeReceipt = false,
        iterable|object|null $customFields = null
    ): Expense {
        if ($data instanceof ExpenseData) {
            $companyId = $expense->company_id;
            $customFields ??= $data->customFields;
            $removeReceipt = $data->is_attachment_receipt_removed;
            $payload = $data->rawPayload;

            if (empty($payload)) {
                $exchangeRate = $data->exchange_rate ?? 1;
                $payload = [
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
            $companyId = $expense->company_id;
            $customFields ??= $data['customFields'] ?? null;
            $payload = Arr::except($data, ['customFields']);
        }

        return DB::transaction(function () use ($expense, $payload, $receipt, $removeReceipt, $customFields, $companyId): Expense {
            $expense = Expense::whereCompany($companyId)
                ->lockForUpdate()
                ->findOrFail($expense->id);
            $expense->update($payload);

            $companyCurrency = CompanySetting::getSetting('currency', $companyId);
            if ((string) ($payload['currency_id'] ?? $expense->currency_id) !== (string) $companyCurrency) {
                ExchangeRateLog::addExchangeRateLog($expense);
            }

            if ($customFields) {
                $customFields = is_string($customFields) ? json_decode($customFields) : $customFields;
                $expense->updateCustomFields($customFields);
            }

            if ($removeReceipt || $receipt) {
                $expense->clearMediaCollection('receipts');
            }
            if ($receipt) {
                $expense->addMedia($receipt)->toMediaCollection('receipts');
            }

            return $expense;
        });
    }
}
