<?php

namespace App\Http\Controllers\V1\Admin\Settings;

use App\Http\Controllers\Controller;
use App\Models\Estimate;
use App\Models\Invoice;
use App\Models\Payment;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Silber\Bouncer\BouncerFacade;

class GetCompanyMailConfigurationController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        abort_unless(
            BouncerFacade::can('send-invoice', Invoice::class)
                || BouncerFacade::can('send-estimate', Estimate::class)
                || BouncerFacade::can('send-payment', Payment::class),
            403
        );

        $mailConfig = [
            'from_name' => config('mail.from.name'),
            'from_mail' => config('mail.from.address'),
        ];

        return response()->json($mailConfig);
    }
}
