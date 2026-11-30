<?php

namespace App\Actions\FileDisk;

use App\Actions\Action;
use App\Models\FileDisk;
use Illuminate\Support\Facades\DB;

class UpdateFileDisk implements Action
{
    public function __invoke(FileDisk $disk, array $data): FileDisk
    {
        return DB::transaction(function () use ($disk, $data): FileDisk {
            if (! $disk->setAsDefault() && ! empty($data['set_as_default'])) {
                FileDisk::whereCompany($disk->company_id)
                    ->where('id', '!=', $disk->id)
                    ->update(['set_as_default' => false]);
            }

            $disk->update([
                'credentials' => $data['credentials'] ?? $disk->credentials,
                'name' => $data['name'] ?? $disk->name,
                'driver' => $data['driver'] ?? $disk->driver,
                ...(! $disk->setAsDefault() ? [
                    'set_as_default' => (bool) ($data['set_as_default'] ?? false),
                ] : []),
            ]);

            return $disk->refresh();
        });
    }
}
