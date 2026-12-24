<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Every value Vouchify reads from an address is plain text. One sent as a list (?q[]=1) is dropped here, as if it was not sent:
 * the lists cast it to text, which was a server error (QA-31).
 */
class PlainQuery
{
    public function handle(Request $request, Closure $next): Response
    {
        $request->query->replace(array_filter($request->query->all(), fn ($v) => ! is_array($v)));

        return $next($request);
    }
}
