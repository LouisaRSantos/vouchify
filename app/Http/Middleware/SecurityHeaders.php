<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * What a browser must not do with our answers (docs/rules.md, Browser safety; QA-20): show them inside another site's page, guess a file's
 * type, or tell another site which page a person came from. On the live site it also remembers to use HTTPS only.
 */
class SecurityHeaders
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);
        $response->headers->set('X-Frame-Options', 'DENY');
        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->headers->set('Referrer-Policy', 'same-origin');
        if ($request->secure() && app()->isProduction()) {
            $response->headers->set('Strict-Transport-Security', 'max-age=31536000'); // this address only: the company's other sites are not ours to decide for
        }

        return $response;
    }
}
