<?php

namespace App\Policies;

use App\Models\Note;
use App\Models\User;
use App\Traits\AuthorizesActiveCompany;
use Illuminate\Auth\Access\HandlesAuthorization;
use Silber\Bouncer\BouncerFacade;

class NotePolicy
{
    use HandlesAuthorization;
    use AuthorizesActiveCompany;

    public function manageNotes(User $user, ?Note $note = null): bool
    {
        if ($note && ! $this->withinActiveCompany($user, $note)) {
            return false;
        }

        if (BouncerFacade::can('manage-all-notes', Note::class)) {
            return true;
        }

        return false;
    }

    public function viewNotes(User $user, ?Note $note = null): bool
    {
        if ($note && ! $this->withinActiveCompany($user, $note)) {
            return false;
        }

        if (BouncerFacade::can('view-all-notes', Note::class)) {
            return true;
        }

        return false;
    }
}
