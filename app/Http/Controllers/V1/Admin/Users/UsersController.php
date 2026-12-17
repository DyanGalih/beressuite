<?php

namespace App\Http\Controllers\V1\Admin\Users;

use App\Http\Controllers\Controller;
use App\Http\Requests\DeleteUserRequest;
use App\Http\Requests\UserRequest;
use App\Http\Resources\UserResource;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class UsersController extends Controller
{
    /**
     * Display a listing of the resource.
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        $this->authorize('viewAny', User::class);

        $limit = $request->has('limit') ? $request->limit : 10;

        $user = $request->user();
        $companyId = $request->header('company');

        $users = User::whereCompany($companyId)
            ->applyFilters($request->all())
            ->where('id', '<>', $user->id)
            ->with(['companies.address.country', 'companies.roles'])
            ->latest()
            ->paginate($limit);

        return UserResource::collection($users)
            ->additional(['meta' => [
                'user_total_count' => User::whereCompany($companyId)->count(),
            ]]);
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(UserRequest $request): UserResource
    {
        $this->authorize('create', User::class);

        $user = User::createFromPayload(
            $request->getUserPayload(),
            $request->companies,
            $request->header('company')
        );

        $user->load(['companies.address.country', 'companies.roles']);

        return new UserResource($user);
    }

    /**
     * Display the specified resource.
     */
    public function show(User $user): UserResource
    {
        $this->authorize('view', $user);

        $user->load(['companies.address.country', 'companies.roles']);

        return new UserResource($user);
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(UserRequest $request, User $user): UserResource
    {
        $this->authorize('update', $user);

        $user->updateFromPayload($request->getUserPayload(), $request->getCompaniesPayload());

        $user->load(['companies.address.country', 'companies.roles']);

        return new UserResource($user);
    }

    /**
     * Delete multiple users.
     */
    public function delete(DeleteUserRequest $request): JsonResponse
    {
        $this->authorize('delete multiple users', User::class);

        if ($request->users) {
            User::deleteUsers($request->users);
        }

        return response()->json([
            'success' => true,
        ]);
    }
}
