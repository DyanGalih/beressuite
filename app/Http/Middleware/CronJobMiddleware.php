<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;

class CronJobMiddleware
{
    /**
     * Handle an incoming request.
     *
     * @return mixed
     */
    public function handle(Request $request, Closure $next)
    {
        $providedToken = $request->header('x-authorization-token');
        $configuredToken = config('services.cron_job.auth_token');

        if (is_string($providedToken)
            && $providedToken !== ''
            && is_string($configuredToken)
            && $configuredToken !== ''
            && hash_equals($configuredToken, $providedToken)) {
            return $next($request);
        }

        return response()->json(['unauthorized'], 401);
    }
}
