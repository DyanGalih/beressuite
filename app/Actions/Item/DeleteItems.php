<?php

namespace App\Actions\Item;

use App\Actions\Action;
use App\Models\Item;
use Illuminate\Support\Facades\DB;

class DeleteItems implements Action
{
    /**
     * @param array<int|string> $ids
     */
    public function __invoke(array $ids, int|string $companyId): bool
    {
        return DB::transaction(function () use ($ids, $companyId): bool {
            Item::whereCompany($companyId)->whereIn('id', $ids)->get()->each->delete();

            return true;
        });
    }
}
