<?php

namespace App\Http\Middleware;

use App\Models\Company;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class CustomerPortalMiddleware
{
    /**
     * Handle an incoming request.
     *
     * @param  \Closure(\Illuminate\Http\Request): (\Illuminate\Http\Response|\Illuminate\Http\RedirectResponse)  $next
     * @return \Illuminate\Http\Response|\Illuminate\Http\RedirectResponse
     */
    public function handle(Request $request, Closure $next)
    {
        $user = Auth::guard('customer')->user();

        if (! $user || ! $user->enable_portal) {
            Auth::guard('customer')->logout();

            return response('Unauthorized.', 401);
        }

        $company = $request->route('company');
        if (! $company instanceof Company) {
            $company = Company::where('slug', $company)->firstOrFail();
            $request->route()->setParameter('company', $company);
        }

        if ((int) $user->company_id !== (int) $company->id) {
            abort(403, 'Customer does not belong to this company.');
        }

        return $next($request);
    }
}
