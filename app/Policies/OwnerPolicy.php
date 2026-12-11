<?php

namespace App\Policies;

use App\Models\User;
use Illuminate\Auth\Access\HandlesAuthorization;

class OwnerPolicy
{
    use HandlesAuthorization;

    public function managedByOwner(User $user): bool
    {
        if ($user->isOwnerForCompany(request()->header('company'))) {
            return true;
        }

        return false;
    }
}
