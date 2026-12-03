<?php

namespace App\Traits;

use App\Models\PersonalAccessToken;
use App\Models\User;

trait AuthorizesActiveCompany
{
    /**
     * Single owner of the tenant-equality rule for object-bound policies: the record's
     * company must be one the user belongs to and, when a company is active (the session
     * header, or the company a Sanctum token is pinned to), it must equal that company.
     *
     * Membership alone is not enough: a user in companies A and B holding a token pinned
     * to A would otherwise be able to address a company-B record by id. Policies read the
     * active company from the request directly, which is the existing convention across
     * app/Policies; CompanyMiddleware is what makes that header trustworthy for tokens.
     */
    protected function withinActiveCompany(User $user, ?object $model): bool
    {
        if ($model === null) {
            return true;
        }

        return $this->activeCompanyMatches($user, $model->company_id);
    }

    /**
     * Id-based form for policies bound to a Company itself, such as the dashboard and
     * report gates, where the company being acted on is the model rather than a foreign
     * key on it. A null id denies: there is no company to prove access to.
     */
    protected function activeCompanyMatches(User $user, int|string|null $companyId): bool
    {
        if ($companyId === null) {
            return false;
        }

        $activeCompany = $this->resolveActiveCompany($user);

        return $user->hasCompany($companyId)
            && (! $activeCompany || (int) $companyId === (int) $activeCompany);
    }

    /**
     * Resolve the company a request is acting within. CompanyMiddleware sets the header for
     * every route in the API group, but routes outside it, such as the report endpoints in
     * routes/web.php, never do. For those, a bearer token is still bound to exactly one
     * company, so its pinned company is authoritative. A browser session resolves to null
     * and keeps membership-only behaviour, which is what the report company picker relies
     * on to browse any of a user's own companies.
     */
    private function resolveActiveCompany(User $user): int|string|null
    {
        $activeCompany = request()->header('company');

        if ($activeCompany !== null && $activeCompany !== '') {
            return $activeCompany;
        }

        $token = $user->currentAccessToken();

        if ($token instanceof PersonalAccessToken && is_numeric($token->company_id)) {
            return $token->company_id;
        }

        return null;
    }
}
