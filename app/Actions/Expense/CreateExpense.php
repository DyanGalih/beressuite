<?php

namespace App\Actions\Expense;

use App\Actions\Action;
use App\Models\CompanySetting;
use App\Models\ExchangeRateLog;
use App\Models\Expense;
use Illuminate\Support\Facades\DB;

class CreateExpense implements Action
{
    public function __invoke(
        array $data,
        mixed $receipt = null,
        iterable|object|null $customFields = null
    ): Expense {
        $customFields ??= $data['customFields'] ?? null;
        unset($data['customFields']);

        return DB::transaction(function () use ($data, $receipt, $customFields): Expense {
            $expense = Expense::create($data);

            if ((string) $expense->currency_id !== (string) CompanySetting::getSetting('currency', $expense->company_id)) {
                ExchangeRateLog::addExchangeRateLog($expense);
            }

            if ($receipt) {
                $expense->addMedia($receipt)->toMediaCollection('receipts');
            }

            if ($customFields) {
                $expense->addCustomFields($customFields);
            }

            return $expense;
        });
    }
}
