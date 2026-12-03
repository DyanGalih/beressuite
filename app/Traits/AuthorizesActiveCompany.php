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
     * Resolve the company a request is acting within. A pinned token's company is a property
     * of the credential, so it must outrank the request header: CompanyMiddleware normalises
     * the header inside the API group, where the two always agree, but routes outside it —
     * such as the report endpoints in routes/web.php — leave the header exactly as the caller
     * sent it. Consulting the header first would let a token pinned to one company reach
     * another simply by naming it in a header. A browser session has no PersonalAccessToken
     * and falls through to the header, keeping membership-only behaviour for the report
     * company picker.
     */
    private function resolveActiveCompany(User $user): int|string|null
    {
        $token = $user->currentAccessToken();

        if ($token instanceof PersonalAccessToken && is_numeric($token->company_id)) {
            return (int) $token->company_id;
        }

        $activeCompany = request()->header('company');

        return ($activeCompany !== null && $activeCompany !== '') ? $activeCompany : null;
    }
}
