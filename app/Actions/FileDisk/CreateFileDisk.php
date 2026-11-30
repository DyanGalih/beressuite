<?php

namespace App\Actions\FileDisk;

use App\Actions\Action;
use App\Models\FileDisk;
use Illuminate\Support\Facades\DB;

class CreateFileDisk implements Action
{
    public function __invoke(int|string $companyId, array $data): FileDisk
    {
        return DB::transaction(function () use ($companyId, $data): FileDisk {
            if (! empty($data['set_as_default'])) {
                FileDisk::whereCompany($companyId)->update(['set_as_default' => false]);
            }

            return FileDisk::create([
                'credentials' => $data['credentials'] ?? [],
                'name' => $data['name'],
                'driver' => $data['driver'],
                'set_as_default' => (bool) ($data['set_as_default'] ?? false),
                'company_id' => $companyId,
            ]);
        });
    }
}
