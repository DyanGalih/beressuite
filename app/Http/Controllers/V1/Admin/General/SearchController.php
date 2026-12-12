<?php

namespace App\Http\Controllers\V1\Admin\General;

use App\Http\Controllers\Controller;
use App\Models\Customer;
use App\Models\User;
use Illuminate\Http\Request;

class SearchController extends Controller
{
    /**
     * Handle the incoming request.
     *
     * @return \Illuminate\Http\Response
     */
    public function __invoke(Request $request): \Illuminate\Http\JsonResponse
    {
        $this->authorize('viewAny', Customer::class);

        $user = $request->user();

        $customers = Customer::applyFilters($request->only(['search']))
            ->whereCompany($request->header('company'))
            ->latest()
            ->paginate(10);

        if ($user->isOwnerForCompany($request->header('company'))) {
            $users = User::applyFilters($request->only(['search']))
                ->whereCompany($request->header('company'))
                ->latest()
                ->paginate(10);
        }

        return response()->json([
            'customers' => $customers,
            'users' => $users ?? [],
        ]);
    }
}
