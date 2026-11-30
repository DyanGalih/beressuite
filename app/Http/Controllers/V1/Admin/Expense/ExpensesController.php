<?php

namespace App\Http\Controllers\V1\Admin\Expense;

use App\Actions\Expense\CreateExpense;
use App\Actions\Expense\UpdateExpense;
use App\Http\Controllers\Controller;
use App\Http\Requests\DeleteExpensesRequest;
use App\Http\Requests\ExpenseRequest;
use App\Http\Resources\ExpenseResource;
use App\Models\Expense;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class ExpensesController extends Controller
{
    /**
     * Display a listing of the resource.
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        $this->authorize('viewAny', Expense::class);

        $limit = $request->has('limit') ? $request->limit : 10;

        $expenses = Expense::with([
                'category' => fn ($query) => $query->where('expense_categories.company_id', $request->header('company')),
                'creator',
                'fields',
            ])
            ->whereCompany($request->header('company'))
            ->leftJoin('customers', function ($join) use ($request) {
                $join->on('customers.id', '=', 'expenses.customer_id')
                    ->where('customers.company_id', $request->header('company'));
            })
            ->join('expense_categories', function ($join) use ($request) {
                $join->on('expense_categories.id', '=', 'expenses.expense_category_id')
                    ->where('expense_categories.company_id', $request->header('company'));
            })
            ->applyFilters($request->all())
            ->select('expenses.*', 'expense_categories.name', 'customers.name as user_name')
            ->paginateData($limit);

        return (ExpenseResource::collection($expenses))
            ->additional(['meta' => [
                'expense_total_count' => Expense::whereCompany($request->header('company'))->count(),
            ]]);
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(ExpenseRequest $request): ExpenseResource
    {
        $this->authorize('create', Expense::class);

        $customFields = $request->input('customFields');
        $expense = app(CreateExpense::class)(
            $request->getExpensePayload(),
            $request->file('attachment_receipt'),
            $customFields ? json_decode($customFields) : null
        );

        return new ExpenseResource($expense);
    }

    /**
     * Display the specified resource.
     */
    public function show(Expense $expense): ExpenseResource
    {
        $this->authorize('view', $expense);

        return new ExpenseResource($expense);
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(ExpenseRequest $request, Expense $expense): ExpenseResource
    {
        $this->authorize('update', $expense);

        $customFields = $request->input('customFields');
        $expense = app(UpdateExpense::class)(
            $expense,
            $request->getExpensePayload(),
            $request->file('attachment_receipt'),
            $request->boolean('is_attachment_receipt_removed'),
            $customFields ? json_decode($customFields) : null
        );

        return new ExpenseResource($expense);
    }

    /**
     * Remove the specified resources from storage.
     */
    public function delete(DeleteExpensesRequest $request): JsonResponse
    {
        $this->authorize('delete multiple expenses');

        Expense::destroy($request->ids);

        return response()->json([
            'success' => true,
        ]);
    }
}
