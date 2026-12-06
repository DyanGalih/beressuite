<?php

namespace App\Policies;

use App\Models\ExchangeRateProvider;
use App\Models\User;
use App\Traits\AuthorizesActiveCompany;
use Illuminate\Auth\Access\HandlesAuthorization;
use Silber\Bouncer\BouncerFacade;

class ExchangeRateProviderPolicy
{
    use HandlesAuthorization;
    use AuthorizesActiveCompany;

    /**
     * Determine whether the user can view any models.
     */
    public function viewAny(User $user): bool
    {
        if (BouncerFacade::can('view-exchange-rate-provider', ExchangeRateProvider::class)) {
            return true;
        }

        return false;
    }

    /**
     * Determine whether the user can view the model.
     */
    public function view(User $user, ExchangeRateProvider $exchangeRateProvider): bool
    {
        if (
            BouncerFacade::can('view-exchange-rate-provider', $exchangeRateProvider)
            && $this->withinActiveCompany($user, $exchangeRateProvider)
        ) {
            return true;
        }

        return false;
    }

    /**
     * Determine whether the user can create models.
     */
    public function create(User $user): bool
    {
        if (BouncerFacade::can('create-exchange-rate-provider', ExchangeRateProvider::class)) {
            return true;
        }

        return false;
    }

    /**
     * Determine whether the user can update the model.
     */
    public function update(User $user, ExchangeRateProvider $exchangeRateProvider): bool
    {
        if (
            BouncerFacade::can('edit-exchange-rate-provider', $exchangeRateProvider)
            && $this->withinActiveCompany($user, $exchangeRateProvider)
        ) {
            return true;
        }

        return false;
    }

    /**
     * Determine whether the user can delete the model.
     */
    public function delete(User $user, ExchangeRateProvider $exchangeRateProvider): bool
    {
        if (
            BouncerFacade::can('delete-exchange-rate-provider', $exchangeRateProvider)
            && $this->withinActiveCompany($user, $exchangeRateProvider)
        ) {
            return true;
        }

        return false;
    }

    // restore() and forceDelete() are intentionally left as they were: they return no
    // verdict, so the Gate defers to the ability check. Declaring bool here would turn
    // "no opinion" into a hard deny, which is a behavior change outside this task.
    public function restore(User $user, ExchangeRateProvider $exchangeRateProvider)
    {
        //
    }

    public function forceDelete(User $user, ExchangeRateProvider $exchangeRateProvider)
    {
        //
    }
}
