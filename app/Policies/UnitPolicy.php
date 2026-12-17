<?php

namespace App\Policies;

use App\Models\Item;
use App\Models\Unit;
use App\Models\User;
use App\Traits\AuthorizesActiveCompany;
use Illuminate\Auth\Access\HandlesAuthorization;
use Silber\Bouncer\BouncerFacade;

class UnitPolicy
{
    use HandlesAuthorization;
    use AuthorizesActiveCompany;

    /**
     * Determine whether the user can view any models.
     *
     * @return mixed
     */
    public function viewAny(User $user): bool
    {
        if (BouncerFacade::can('view-item', Item::class)) {
            return true;
        }

        return false;
    }

    /**
     * Determine whether the user can view the model.
     *
     * @return mixed
     */
    public function view(User $user, Unit $unit): bool
    {
        if (BouncerFacade::can('view-item', Item::class) && $this->withinActiveCompany($user, $unit)) {
            return true;
        }

        return false;
    }

    /**
     * Determine whether the user can create models.
     *
     * @return mixed
     */
    public function create(User $user): bool
    {
        if (BouncerFacade::can('create-item', Item::class)) {
            return true;
        }

        return false;
    }

    /**
     * Determine whether the user can update the model.
     *
     * @return mixed
     */
    public function update(User $user, Unit $unit): bool
    {
        if (BouncerFacade::can('edit-item', Item::class) && $this->withinActiveCompany($user, $unit)) {
            return true;
        }

        return false;
    }

    /**
     * Determine whether the user can delete the model.
     *
     * @return mixed
     */
    public function delete(User $user, Unit $unit): bool
    {
        if (BouncerFacade::can('delete-item', Item::class) && $this->withinActiveCompany($user, $unit)) {
            return true;
        }

        return false;
    }

    /**
     * Determine whether the user can restore the model.
     *
     * @return mixed
     */
    public function restore(User $user, Unit $unit): bool
    {
        if (BouncerFacade::can('delete-item', Item::class) && $this->withinActiveCompany($user, $unit)) {
            return true;
        }

        return false;
    }

    /**
     * Determine whether the user can permanently delete the model.
     *
     * @return mixed
     */
    public function forceDelete(User $user, Unit $unit): bool
    {
        if (BouncerFacade::can('delete-item', Item::class) && $this->withinActiveCompany($user, $unit)) {
            return true;
        }

        return false;
    }
}
