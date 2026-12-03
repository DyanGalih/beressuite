<?php

namespace App\Policies;

use App\Models\Company;
use App\Models\User;
use App\Traits\AuthorizesActiveCompany;
use Illuminate\Auth\Access\HandlesAuthorization;
use Silber\Bouncer\BouncerFacade;

class ReportPolicy
{
    use HandlesAuthorization;
    use AuthorizesActiveCompany;

    public function viewReport(User $user, Company $company): bool
    {
        // The controller resolves $company from a route hash, not from the authenticated
        // company, so membership alone lets a multi-company caller read a foreign report.
        if (! $this->activeCompanyMatches($user, $company->id)) {
            return false;
        }

        BouncerFacade::scope()->to($company->id);

        return (bool) BouncerFacade::can('view-financial-reports');
    }
}
