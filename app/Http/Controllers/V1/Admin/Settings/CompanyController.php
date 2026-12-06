<?php

namespace App\Http\Controllers\V1\Admin\Settings;

use App\Http\Controllers\Controller;
use App\Http\Requests\AvatarRequest;
use App\Http\Requests\CompanyLogoRequest;
use App\Http\Requests\CompanyRequest;
use App\Http\Requests\ProfileRequest;
use App\Http\Resources\CompanyResource;
use App\Http\Resources\UserResource;
use App\Models\Company;
use App\Models\Invoice;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class CompanyController extends Controller
{
    public function getUser(Request $request): UserResource
    {
        $user = $request->user();

        $this->loadUserCompanies($request);

        return new UserResource($user);
    }

    public function updateProfile(ProfileRequest $request): UserResource
    {
        $user = $request->user();

        $user->update($request->safe()->except(['current_password']));

        $this->loadUserCompanies($request);

        return new UserResource($user);
    }

    public function updateCompany(CompanyRequest $request): CompanyResource
    {
        $company = Company::find($request->header('company'));

        $this->authorize('manage company', $company);

        DB::transaction(function () use ($company, $request): void {
            $company->update($request->getCompanyPayload());

            $company->address()->updateOrCreate(['company_id' => $company->id], $request->address);

            Invoice::flushCompanyDetailCachesAfterCommit($company->id);
        });

        $company->load('address.country');

        return new CompanyResource($company);
    }

    public function uploadCompanyLogo(CompanyLogoRequest $request): JsonResponse
    {
        $company = Company::find($request->header('company'));

        $this->authorize('manage company', $company);

        $data = json_decode($request->company_logo);

        if (isset($request->is_company_logo_removed) && (bool) $request->is_company_logo_removed) {
            $company->clearMediaCollection('logo');
        }
        if ($data) {
            $company = Company::find($request->header('company'));

            if ($company) {
                $company->clearMediaCollection('logo');

                $company->addMediaFromBase64($data->data)
                    ->usingFileName($data->name)
                    ->toMediaCollection('logo');
            }
        }

        if ($company) {
            Invoice::flushCompanyDetailCachesAfterCommit($company->id);
        }

        return response()->json([
            'success' => true,
        ]);
    }

    public function uploadAvatar(AvatarRequest $request): UserResource
    {
        $user = auth()->user();

        if (isset($request->is_admin_avatar_removed) && (bool) $request->is_admin_avatar_removed) {
            $user->clearMediaCollection('admin_avatar');
        }
        if ($user && $request->hasFile('admin_avatar')) {
            $user->clearMediaCollection('admin_avatar');

            $user->addMediaFromRequest('admin_avatar')
                ->toMediaCollection('admin_avatar');
        }

        if ($user && $request->has('avatar')) {
            $data = json_decode($request->avatar);
            $user->clearMediaCollection('admin_avatar');

            $user->addMediaFromBase64($data->data)
                ->usingFileName($data->name)
                ->toMediaCollection('admin_avatar');
        }

        $this->loadUserCompanies($request);

        return new UserResource($user);
    }

    private function loadUserCompanies(Request $request): void
    {
        $user = $request->user();
        $companies = $user->companies()->with('address.country');

        if ($user->isTokenAuthenticated()) {
            $companies->whereKey($request->header('company'));
        }

        $user->setRelation('companies', $companies->get());
    }
}
