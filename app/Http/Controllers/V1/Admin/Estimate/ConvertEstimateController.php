<?php

namespace App\Http\Controllers\V1\Admin\Estimate;

use App\Actions\Estimate\ConvertEstimate;
use App\Http\Controllers\Controller;
use App\Http\Resources\InvoiceResource;
use App\Models\Estimate;
use App\Models\Invoice;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class ConvertEstimateController extends Controller
{
    public function __invoke(Request $request, Estimate $estimate): InvoiceResource
    {
        $this->authorize('view', $estimate);
        $this->authorize('create', Invoice::class);

        $invoice = app(ConvertEstimate::class)($estimate, Auth::id());

        return new InvoiceResource($invoice);
    }
}
