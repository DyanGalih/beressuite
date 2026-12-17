<?php

namespace App\Policies;

use App\Models\Company;
use App\Models\User;
use App\Traits\AuthorizesActiveCompany;
use Illuminate\Auth\Access\HandlesAuthorization;

class CompanyPolicy
{
    use AuthorizesActiveCompany;
    use HandlesAuthorization;

    public function create(User $user): bool
    {
        return $user->isOwnerForCompany(request()->header('company'))
            && $this->activeCompanyMatches($user, request()->header('company'));
    }

    public function delete(User $user, Company $company): bool
    {
        return $user->id == $company->owner_id && $this->activeCompanyMatches($user, $company->id);
    }

    public function transferOwnership(User $user, Company $company): bool
    {
        return $user->id == $company->owner_id && $this->activeCompanyMatches($user, $company->id);
    }
}
