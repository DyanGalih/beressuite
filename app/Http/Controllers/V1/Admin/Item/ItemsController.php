<?php

namespace App\Http\Controllers\V1\Admin\Item;

use App\Actions\Item\CreateItem;
use App\Actions\Item\DeleteItems;
use App\Actions\Item\UpdateItem;
use App\Data\Item\ItemData;
use App\Data\Item\ItemTableData;
use App\Http\Controllers\Controller;
use App\Http\Requests\DeleteItemsRequest;
use App\Http\Requests\ItemsRequest;
use App\Http\Resources\ItemResource;
use App\Models\Item;
use App\Models\TaxType;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Resources\Json\JsonResource;

class ItemsController extends Controller
{
    /**
     * Retrieve a list of existing Items.
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        $this->authorize('viewAny', Item::class);

        $limit = $request->has('limit') ? $request->limit : 10;

        $items = Item::whereCompany($request->header('company'))
            ->with(['unit', 'taxes.taxType'])
            ->leftJoin('units', 'units.id', '=', 'items.unit_id')
            ->applyFilters($request->all())
            ->select([
                'items.id',
                'items.company_id',
                'items.unit_id',
                'items.name',
                'items.description',
                'items.price',
                'items.created_at',
                'units.name as unit_name',
            ])
            ->latest('items.created_at')
            ->paginateData($limit);

        $items = $items instanceof LengthAwarePaginator
            ? $items->through(fn (Item $item) => ItemTableData::fromModel($item))
            : $items->map(fn (Item $item) => ItemTableData::fromModel($item));
        $taxTypes = TaxType::whereCompany($request->header('company'))
            ->latest()
            ->paginate(100, ['*'], 'tax_types_page');

        return (JsonResource::collection($items))
            ->additional(['meta' => [
                'tax_types' => $taxTypes->items(),
                'tax_types_pagination' => [
                    'endpoint' => '/api/v1/tax-types',
                    'page' => 1,
                    'limit' => 100,
                    'last_page' => $taxTypes->lastPage(),
                    'total' => $taxTypes->total(),
                ],
                'item_total_count' => Item::whereCompany($request->header('company'))->count(),
            ]]);
    }

    /**
     * Create Item.
     */
    public function store(ItemsRequest $request): ItemResource
    {
        $this->authorize('create', Item::class);

        $data = ItemData::fromRequest($request);
        $item = (new CreateItem())($data, $request->header('company'), $request->user()->id);
        $item->loadMissing(['unit', 'company', 'taxes.taxType', 'currency']);

        return new ItemResource($item);
    }

    /**
     * get an existing Item.
     */
    public function show(Item $item): ItemResource
    {
        $this->authorize('view', $item);
        $item->loadMissing(['unit', 'company', 'taxes.taxType', 'currency']);

        return new ItemResource($item);
    }

    /**
     * Update an existing Item.
     */
    public function update(ItemsRequest $request, Item $item): ItemResource
    {
        $this->authorize('update', $item);

        $data = ItemData::fromRequest($request);
        $item = (new UpdateItem())($item, $data, $request->header('company'));
        $item->loadMissing(['unit', 'company', 'taxes.taxType', 'currency']);

        return new ItemResource($item);
    }

    /**
     * Delete a list of existing Items.
     */
    public function delete(DeleteItemsRequest $request): JsonResponse
    {
        $this->authorize('delete multiple items');

        (new DeleteItems())($request->ids, $request->header('company'));

        return response()->json([
            'success' => true,
        ]);
    }
}
