<?php

namespace App\Policies;

use App\Models\User;
use Illuminate\Auth\Access\HandlesAuthorization;

class ModulesPolicy
{
    use HandlesAuthorization;

    public function manageModules(User $user): bool
    {
        if ($user->isOwnerForCompany(request()->header('company'))) {
            return true;
        }

        return false;
    }
}
