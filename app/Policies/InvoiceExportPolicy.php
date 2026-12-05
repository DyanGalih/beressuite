<?php

namespace App\Policies;

use App\Models\Invoice;
use App\Models\InvoiceExport;
use App\Models\User;
use App\Traits\AuthorizesActiveCompany;
use Illuminate\Auth\Access\HandlesAuthorization;
use Silber\Bouncer\BouncerFacade;

class InvoiceExportPolicy
{
    use HandlesAuthorization;
    use AuthorizesActiveCompany;

    public function create(User $user): bool
    {
        return BouncerFacade::can('view-invoice', Invoice::class);
    }

    public function view(User $user, InvoiceExport $export): bool
    {
        return $this->withinActiveCompany($user, $export)
            && BouncerFacade::can('view-invoice', Invoice::class);
    }

    public function download(User $user, InvoiceExport $export): bool
    {
        return $this->view($user, $export);
    }
}
