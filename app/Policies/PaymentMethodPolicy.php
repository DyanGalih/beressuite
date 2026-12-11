<?php

namespace App\Policies;

use App\Models\Payment;
use App\Models\PaymentMethod;
use App\Models\User;
use App\Traits\AuthorizesActiveCompany;
use Illuminate\Auth\Access\HandlesAuthorization;
use Silber\Bouncer\BouncerFacade;

class PaymentMethodPolicy
{
    use HandlesAuthorization;
    use AuthorizesActiveCompany;

    /**
     * Determine whether the user can view any models.
     */
    public function viewAny(User $user): bool
    {
        return (bool) BouncerFacade::can('view-payment', Payment::class);
    }

    /**
     * Determine whether the user can view the model.
     */
    public function view(User $user, PaymentMethod $paymentMethod): bool
    {
        return BouncerFacade::can('view-payment', Payment::class) && $this->withinActiveCompany($user, $paymentMethod);
    }

    /**
     * Determine whether the user can create models.
     */
    public function create(User $user): bool
    {
        return (bool) BouncerFacade::can('create-payment', Payment::class);
    }

    /**
     * Determine whether the user can update the model.
     */
    public function update(User $user, PaymentMethod $paymentMethod): bool
    {
        return BouncerFacade::can('edit-payment', Payment::class) && $this->withinActiveCompany($user, $paymentMethod);
    }

    /**
     * Determine whether the user can delete the model.
     */
    public function delete(User $user, PaymentMethod $paymentMethod): bool
    {
        return BouncerFacade::can('delete-payment', Payment::class) && $this->withinActiveCompany($user, $paymentMethod);
    }

    /**
     * Determine whether the user can restore the model.
     */
    public function restore(User $user, PaymentMethod $paymentMethod): bool
    {
        return BouncerFacade::can('delete-payment', Payment::class) && $this->withinActiveCompany($user, $paymentMethod);
    }

    /**
     * Determine whether the user can permanently delete the model.
     */
    public function forceDelete(User $user, PaymentMethod $paymentMethod): bool
    {
        return BouncerFacade::can('delete-payment', Payment::class) && $this->withinActiveCompany($user, $paymentMethod);
    }
}
