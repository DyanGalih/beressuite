<?php

namespace App\Policies;

use App\Models\Company;
use App\Models\User;
use Illuminate\Auth\Access\HandlesAuthorization;

class SettingsPolicy
{
    use HandlesAuthorization;

    public function manageCompany(User $user, Company $company)
    {
        if ($user->id == $company->owner_id) {
            return true;
        }

        return false;
    }

    public function manageBackups(User $user)
    {
        // Company ownership does not grant installation-wide backup authority.
        return false;
    }

    public function manageFileDisk(User $user)
    {
        if ($user->isOwnerForCompany(request()->header('company'))) {
            return true;
        }

        return false;
    }

    public function manageEmailConfig(User $user)
    {
        if ($user->isOwnerForCompany(request()->header('company'))) {
            return true;
        }

        return false;
    }

    public function manageSettings(User $user)
    {
        if ($user->isOwnerForCompany(request()->header('company'))) {
            return true;
        }

        return false;
    }
}
