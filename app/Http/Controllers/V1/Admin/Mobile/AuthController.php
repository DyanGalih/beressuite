<?php

namespace App\Http\Controllers\V1\Admin\Mobile;

use App\Http\Controllers\Controller;
use App\Http\Requests\LoginRequest;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

class AuthController extends Controller
{
    public function login(LoginRequest $request): JsonResponse
    {
        $user = User::where('email', $request->username)->first();

        if (! $user || ! Hash::check($request->password, $user->password)) {
            throw ValidationException::withMessages([
                'email' => ['The provided credentials are incorrect.'],
            ]);
        }

        $companyId = $request->filled('company') ? (int) $request->input('company') : null;

        if ($companyId !== null && ! $user->hasCompany($companyId)) {
            abort(403, 'User does not belong to the requested company.');
        }

        $companyId ??= $user->companies()->first()?->id;
        $abilities = array_keys(config('api_tokens.abilities', []));

        $token = DB::transaction(function () use ($user, $request, $abilities, $companyId) {
            $newToken = $user->createToken($request->device_name, $abilities);

            if ($companyId !== null) {
                $newToken->accessToken->forceFill(['company_id' => $companyId])->save();
            }

            return $newToken;
        });

        return response()->json([
            'type' => 'Bearer',
            'token' => $token->plainTextToken,
        ]);
    }

    public function logout(Request $request): JsonResponse
    {
        $request->user()->currentAccessToken()->delete();

        return response()->json([
            'success' => true,
        ]);
    }

    public function check(): bool
    {
        return Auth::check();
    }
}
