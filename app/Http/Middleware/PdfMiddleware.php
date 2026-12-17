<?php

namespace App\Http\Middleware;

use App\Models\Estimate;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\PersonalAccessToken;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class PdfMiddleware
{
    /**
     * Handle an incoming request.
     *
     * @param  \Closure(\Illuminate\Http\Request): (\Illuminate\Http\Response|\Illuminate\Http\RedirectResponse)  $next
     * @return \Illuminate\Http\Response|\Illuminate\Http\RedirectResponse
     */
    public function handle(Request $request, Closure $next)
    {
        // Exclude customer authentication tokens from generic PDF access
        if (Auth::guard('customer')->check() && ! Auth::guard('sanctum')->check() && ! Auth::guard('web')->check()) {
            return redirect('/login');
        }

        $user = Auth::guard('sanctum')->user() ?: Auth::guard('web')->user();

        if ($user) {
            $companyId = $request->header('company');
            if ($companyId && ! $user->hasCompany($companyId)) {
                abort(403, 'Unauthorized company access.');
            }

            $token = $user->currentAccessToken();
            if ($token instanceof PersonalAccessToken && $request->bearerToken()) {
                $document = $this->documentFromRoute($request);
                $ability = $this->pdfAbility($document);

                if (! $document
                    || ! is_numeric($token->company_id)
                    || (int) $token->company_id !== (int) $document->company_id
                    || ($companyId && (int) $companyId !== (int) $token->company_id)
                    || ! $ability
                    || ! $token->can($ability)) {
                    abort(403, 'Unauthorized PDF access.');
                }
            }

            return $next($request);
        }

        return redirect('/login');
    }

    private function documentFromRoute(Request $request): Invoice|Estimate|Payment|null
    {
        foreach (['invoice', 'estimate', 'payment'] as $parameter) {
            $document = $request->route($parameter);

            if ($document instanceof Invoice || $document instanceof Estimate || $document instanceof Payment) {
                return $document;
            }
        }

        return null;
    }

    private function pdfAbility(Invoice|Estimate|Payment|null $document): ?string
    {
        return match (true) {
            $document instanceof Invoice => 'invoices:read',
            $document instanceof Estimate => 'estimates:read',
            $document instanceof Payment => 'payments:read',
            default => null,
        };
    }
}
