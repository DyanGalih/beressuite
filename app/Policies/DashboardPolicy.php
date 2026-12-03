<?php

namespace App\Policies;

use App\Models\Company;
use App\Models\User;
use App\Traits\AuthorizesActiveCompany;
use Illuminate\Auth\Access\HandlesAuthorization;
use Silber\Bouncer\BouncerFacade;

class DashboardPolicy
{
    use HandlesAuthorization;
    use AuthorizesActiveCompany;

    public function view(User $user, Company $company): bool
    {
        if (BouncerFacade::can('dashboard') && $this->activeCompanyMatches($user, $company->id)) {
            return true;
        }

        return false;
    }
}
