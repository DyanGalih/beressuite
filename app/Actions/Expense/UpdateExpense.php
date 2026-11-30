<?php

namespace App\Actions\Expense;

use App\Actions\Action;
use App\Models\CompanySetting;
use App\Models\ExchangeRateLog;
use App\Models\Expense;
use Illuminate\Support\Facades\DB;

class UpdateExpense implements Action
{
    public function __invoke(
        Expense $expense,
        array $data,
        mixed $receipt = null,
        bool $removeReceipt = false,
        iterable|object|null $customFields = null
    ): Expense {
        $customFields ??= $data['customFields'] ?? null;
        unset($data['customFields']);

        return DB::transaction(function () use ($expense, $data, $receipt, $removeReceipt, $customFields): Expense {
            $expense = Expense::whereCompany($expense->company_id)
                ->lockForUpdate()
                ->findOrFail($expense->id);
            $expense->update($data);

            if ((string) $expense->currency_id !== (string) CompanySetting::getSetting('currency', $expense->company_id)) {
                ExchangeRateLog::addExchangeRateLog($expense);
            }

            if ($removeReceipt || $receipt) {
                $expense->clearMediaCollection('receipts');
            }
            if ($receipt) {
                $expense->addMedia($receipt)->toMediaCollection('receipts');
            }

            if ($customFields) {
                $expense->updateCustomFields($customFields);
            }

            return $expense;
        });
    }
}
