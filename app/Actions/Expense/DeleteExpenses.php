<?php

namespace App\Actions\Expense;

use App\Actions\Action;
use App\Models\Expense;
use Illuminate\Support\Facades\DB;

class DeleteExpenses implements Action
{
    /**
     * @param array<int|string> $ids
     */
    public function __invoke(array $ids, int|string $companyId): bool
    {
        return DB::transaction(function () use ($ids, $companyId): bool {
            Expense::whereCompany($companyId)->whereIn('id', $ids)->get()->each->delete();

            return true;
        });
    }
}
