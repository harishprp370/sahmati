<?php

namespace Sahmati\Laravel\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Sahmati\Laravel\Consent\ConsentLedger;
use Symfony\Component\HttpFoundation\Response;

/**
 * Route guard: ->middleware('sahmati.consent:marketing') (G-1, G-2).
 * Several purposes may be given: 'sahmati.consent:marketing,analytics' (all required).
 */
class RequireConsent
{
    public function __construct(private ConsentLedger $ledger) {}

    public function handle(Request $request, Closure $next, string ...$purposes): Response
    {
        $user = $request->user();

        abort_if($user === null, 401, 'Sign in required.');

        foreach ($purposes as $purpose) {
            abort_unless($this->ledger->has($user, $purpose), 403, "Consent required for '{$purpose}'.");
        }

        return $next($request);
    }
}
