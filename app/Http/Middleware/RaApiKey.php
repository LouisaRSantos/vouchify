<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** The RA app signs in with one shared key (config/ra.php). No key set means the endpoint is off. 0 queries. */
class RaApiKey
{
    public function handle(Request $request, Closure $next): Response
    {
        $request->headers->set('Accept', 'application/json'); // errors come back as JSON, never a redirect

        $key = (string) config('ra.api_key');
        if ($key === '') {
            return response()->json(['message' => 'The RA endpoint is not switched on.'], 503);
        }
        if (! hash_equals($key, (string) $request->bearerToken())) {
            return response()->json(['message' => 'Unauthorized.'], 401);
        }

        return $next($request);
    }
}
