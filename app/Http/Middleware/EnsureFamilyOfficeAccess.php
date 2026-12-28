<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureFamilyOfficeAccess
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! config('market_screenr.family.enabled')) {
            abort(404);
        }

        $expectedUser = config('market_screenr.family.auth_user');
        $expectedPass = config('market_screenr.family.auth_pass');

        if (filled($expectedUser) && filled($expectedPass)) {
            $providedUser = (string) $request->getUser();
            $providedPass = (string) $request->getPassword();

            if (! hash_equals((string) $expectedUser, $providedUser)
                || ! hash_equals((string) $expectedPass, $providedPass)) {
                return response('Family Office authentication required.', 401, [
                    'WWW-Authenticate' => 'Basic realm="Family Office Command Center"',
                ]);
            }
        }

        return $next($request);
    }
}
