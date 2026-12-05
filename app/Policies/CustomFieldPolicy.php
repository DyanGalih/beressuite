<?php

namespace App\Policies;

use App\Models\CustomField;
use App\Models\User;
use App\Traits\AuthorizesActiveCompany;
use Illuminate\Auth\Access\HandlesAuthorization;
use Silber\Bouncer\BouncerFacade;

class CustomFieldPolicy
{
    use HandlesAuthorization;
    use AuthorizesActiveCompany;

    /**
     * Determine whether the user can view any models.
     */
    public function viewAny(User $user): bool
    {
        if (BouncerFacade::can('view-custom-field', CustomField::class)) {
            return true;
        }

        return false;
    }

    /**
     * Determine whether the user can view the model.
     */
    public function view(User $user, CustomField $customField): bool
    {
        if (
            BouncerFacade::can('view-custom-field', $customField)
            && $this->withinActiveCompany($user, $customField)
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
        if (BouncerFacade::can('create-custom-field', CustomField::class)) {
            return true;
        }

        return false;
    }

    /**
     * Determine whether the user can update the model.
     */
    public function update(User $user, CustomField $customField): bool
    {
        if (
            BouncerFacade::can('edit-custom-field', $customField)
            && $this->withinActiveCompany($user, $customField)
        ) {
            return true;
        }

        return false;
    }

    /**
     * Determine whether the user can delete the model.
     */
    public function delete(User $user, CustomField $customField): bool
    {
        if (
            BouncerFacade::can('delete-custom-field', $customField)
            && $this->withinActiveCompany($user, $customField)
        ) {
            return true;
        }

        return false;
    }

    /**
     * Determine whether the user can restore the model.
     */
    public function restore(User $user, CustomField $customField): bool
    {
        if (
            BouncerFacade::can('delete-custom-field', $customField)
            && $this->withinActiveCompany($user, $customField)
        ) {
            return true;
        }

        return false;
    }

    /**
     * Determine whether the user can permanently delete the model.
     */
    public function forceDelete(User $user, CustomField $customField): bool
    {
        if (
            BouncerFacade::can('delete-custom-field', $customField)
            && $this->withinActiveCompany($user, $customField)
        ) {
            return true;
        }

        return false;
    }
}
