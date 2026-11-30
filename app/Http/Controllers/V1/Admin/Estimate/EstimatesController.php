<?php

namespace App\Http\Controllers\V1\Admin\Estimate;

use App\Actions\Estimate\CreateEstimate;
use App\Actions\Estimate\UpdateEstimate;
use App\Http\Controllers\Controller;
use App\Http\Requests\DeleteEstimatesRequest;
use App\Http\Requests\EstimatesRequest;
use App\Http\Resources\EstimateResource;
use App\Jobs\GenerateEstimatePdfJob;
use App\Models\Estimate;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class EstimatesController extends Controller
{
    public function index(Request $request): AnonymousResourceCollection
    {
        $this->authorize('viewAny', Estimate::class);

        $limit = $request->input('limit', 10);

        $estimates = Estimate::whereCompany($request->header('company'))
            ->join('customers', function ($join) use ($request) {
                $join->on('customers.id', '=', 'estimates.customer_id')
                    ->where('customers.company_id', $request->header('company'));
            })
            ->applyFilters($request->all())
            ->select('estimates.*', 'customers.name')
            ->latest()
            ->paginateData($limit);

        return (EstimateResource::collection($estimates))
            ->additional(['meta' => [
                'estimate_total_count' => Estimate::whereCompany($request->header('company'))->count(),
            ]]);
    }

    public function store(EstimatesRequest $request): EstimateResource|JsonResponse
    {
        $this->authorize('create', Estimate::class);

        $estimate = app(CreateEstimate::class)(
            $request->getEstimatePayload(),
            $request->input('items', []),
            $request->input('taxes', []),
            $request->input('customFields')
        );

        if ($request->has('estimateSend')) {
            app(\App\Actions\Estimate\SendEstimate::class)($estimate, $request->only([
                'from',
                'to',
                'subject',
                'body',
            ]));
        }

        GenerateEstimatePdfJob::dispatch($estimate)->afterCommit();

        return (new EstimateResource($estimate))
            ->response()
            ->setStatusCode(201);
    }

    public function show(Request $request, Estimate $estimate): EstimateResource
    {
        $this->authorize('view', $estimate);

        return new EstimateResource($estimate);
    }

    public function update(EstimatesRequest $request, Estimate $estimate): EstimateResource
    {
        $this->authorize('update', $estimate);

        $estimate = app(UpdateEstimate::class)(
            $estimate,
            $request->getEstimatePayload(),
            $request->input('items', []),
            $request->input('taxes', []),
            $request->input('customFields')
        );

        GenerateEstimatePdfJob::dispatch($estimate, true)->afterCommit();

        return new EstimateResource($estimate);
    }

    public function delete(DeleteEstimatesRequest $request): JsonResponse
    {
        $this->authorize('delete multiple estimates');

        Estimate::destroy($request->ids);

        return response()->json([
            'success' => true,
        ]);
    }
}
