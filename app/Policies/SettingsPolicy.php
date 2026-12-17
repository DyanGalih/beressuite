<?php

namespace App\Policies;

use App\Models\Company;
use App\Models\User;
use App\Traits\AuthorizesActiveCompany;
use Illuminate\Auth\Access\HandlesAuthorization;

class SettingsPolicy
{
    use AuthorizesActiveCompany;
    use HandlesAuthorization;

    public function manageCompany(User $user, Company $company): bool
    {
        return $user->id == $company->owner_id && $this->activeCompanyMatches($user, $company->id);
    }

    public function manageBackups(User $user): bool
    {
        // Company ownership does not grant installation-wide backup authority.
        return false;
    }

    public function manageFileDisk(User $user): bool
    {
        return $user->isOwnerForCompany(request()->header('company'))
            && $this->activeCompanyMatches($user, request()->header('company'));
    }

    public function manageEmailConfig(User $user): bool
    {
        return $user->isOwnerForCompany(request()->header('company'))
            && $this->activeCompanyMatches($user, request()->header('company'));
    }

    public function manageSettings(User $user): bool
    {
        return $user->isOwnerForCompany(request()->header('company'))
            && $this->activeCompanyMatches($user, request()->header('company'));
    }
}
