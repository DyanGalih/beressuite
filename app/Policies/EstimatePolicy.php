<?php

namespace App\Policies;

use App\Models\Estimate;
use App\Models\User;
use App\Traits\AuthorizesActiveCompany;
use Illuminate\Auth\Access\HandlesAuthorization;
use Silber\Bouncer\BouncerFacade;

class EstimatePolicy
{
    use HandlesAuthorization;
    use AuthorizesActiveCompany;

    public function viewAny(User $user): bool
    {
        return (bool) BouncerFacade::can('view-estimate', Estimate::class);
    }

    public function view(User $user, Estimate $estimate): bool
    {
        return BouncerFacade::can('view-estimate', $estimate) && $this->withinActiveCompany($user, $estimate);
    }

    public function create(User $user): bool
    {
        return (bool) BouncerFacade::can('create-estimate', Estimate::class);
    }

    public function update(User $user, Estimate $estimate): bool
    {
        return BouncerFacade::can('edit-estimate', $estimate) && $this->withinActiveCompany($user, $estimate);
    }

    public function delete(User $user, Estimate $estimate): bool
    {
        return BouncerFacade::can('delete-estimate', $estimate) && $this->withinActiveCompany($user, $estimate);
    }

    public function restore(User $user, Estimate $estimate): bool
    {
        return BouncerFacade::can('delete-estimate', $estimate) && $this->withinActiveCompany($user, $estimate);
    }

    public function forceDelete(User $user, Estimate $estimate): bool
    {
        return BouncerFacade::can('delete-estimate', $estimate) && $this->withinActiveCompany($user, $estimate);
    }

    public function send(User $user, Estimate $estimate): bool
    {
        return BouncerFacade::can('send-estimate', $estimate) && $this->withinActiveCompany($user, $estimate);
    }

    public function deleteMultiple(User $user): bool
    {
        return (bool) BouncerFacade::can('delete-estimate', Estimate::class);
    }
}
