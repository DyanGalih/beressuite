<?php

namespace App\Http\Controllers\V1\Admin\Settings;

use App\Http\Controllers\Controller;
use App\Http\Requests\TaxTypeRequest;
use App\Http\Resources\TaxTypeResource;
use App\Models\Invoice;
use App\Models\TaxType;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class TaxTypesController extends Controller
{
    public function index(Request $request): AnonymousResourceCollection
    {
        $this->authorize('viewAny', TaxType::class);

        $limit = $request->has('limit') ? $request->limit : 5;

        $taxTypes = TaxType::applyFilters($request->all())
            ->where('type', TaxType::TYPE_GENERAL)
            ->whereCompany($request->header('company'))
            ->latest()
            ->paginateData($limit);

        return TaxTypeResource::collection($taxTypes);
    }

    public function store(TaxTypeRequest $request): TaxTypeResource
    {
        $this->authorize('create', TaxType::class);

        $taxType = TaxType::create($request->getTaxTypePayload());

        return new TaxTypeResource($taxType);
    }

    public function show(TaxType $taxType): TaxTypeResource
    {
        $this->authorize('view', $taxType);

        return new TaxTypeResource($taxType);
    }

    public function update(TaxTypeRequest $request, TaxType $taxType): TaxTypeResource
    {
        $this->authorize('update', $taxType);
        abort_unless(
            (string) $taxType->company_id === (string) $request->header('company'),
            403,
            'Resource does not belong to the active company.'
        );

        $taxType->update($request->getTaxTypePayload());

        // Cached invoice payloads embed the full nested tax_type (TaxTypeResource).
        if ($taxType->wasChanged(['name', 'percent', 'compound_tax', 'description', 'collective_tax'])) {
            Invoice::flushTaxTypeDetailCachesAfterCommit($taxType);
        }

        return new TaxTypeResource($taxType);
    }

    public function destroy(TaxType $taxType): JsonResponse
    {
        $this->authorize('delete', $taxType);

        if ($taxType->taxes() && $taxType->taxes()->count() > 0) {
            return respondJson('taxes_attached', 'Taxes Attached.');
        }

        $taxType->delete();

        return response()->json([
            'success' => true,
        ]);
    }
}
