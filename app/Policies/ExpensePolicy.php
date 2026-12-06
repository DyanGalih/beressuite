<?php

namespace App\Policies;

use App\Models\Expense;
use App\Models\User;
use App\Traits\AuthorizesActiveCompany;
use Illuminate\Auth\Access\HandlesAuthorization;
use Silber\Bouncer\BouncerFacade;

class ExpensePolicy
{
    use HandlesAuthorization;
    use AuthorizesActiveCompany;

    /**
     * Determine whether the user can view any models.
     */
    public function viewAny(User $user): bool
    {
        return (bool) BouncerFacade::can('view-expense', Expense::class);
    }

    /**
     * Determine whether the user can view the model.
     */
    public function view(User $user, Expense $expense): bool
    {
        return BouncerFacade::can('view-expense', $expense) && $this->withinActiveCompany($user, $expense);
    }

    /**
     * Determine whether the user can create models.
     */
    public function create(User $user): bool
    {
        return (bool) BouncerFacade::can('create-expense', Expense::class);
    }

    /**
     * Determine whether the user can update the model.
     */
    public function update(User $user, Expense $expense): bool
    {
        return BouncerFacade::can('edit-expense', $expense) && $this->withinActiveCompany($user, $expense);
    }

    /**
     * Determine whether the user can delete the model.
     */
    public function delete(User $user, Expense $expense): bool
    {
        return BouncerFacade::can('delete-expense', $expense) && $this->withinActiveCompany($user, $expense);
    }

    /**
     * Determine whether the user can restore the model.
     */
    public function restore(User $user, Expense $expense): bool
    {
        return BouncerFacade::can('delete-expense', $expense) && $this->withinActiveCompany($user, $expense);
    }

    /**
     * Determine whether the user can permanently delete the model.
     */
    public function forceDelete(User $user, Expense $expense): bool
    {
        return BouncerFacade::can('delete-expense', $expense) && $this->withinActiveCompany($user, $expense);
    }

    /**
     * Determine whether the user can delete models.
     */
    public function deleteMultiple(User $user): bool
    {
        return (bool) BouncerFacade::can('delete-expense', Expense::class);
    }
}
