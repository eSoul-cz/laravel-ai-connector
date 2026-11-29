<?php

declare(strict_types=1);

namespace ESoul\LaravelAiConnector\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** The consent screen must not be framed (clickjacking): the page that approves a connection is never shown inside another page. */
final class DenyFraming
{
    /** @param  Closure(Request): Response  $next */
    public function handle(Request $request, Closure $next): Response {
        $response = $next($request);
        $response->headers->set('X-Frame-Options', 'DENY');
        $response->headers->set('Content-Security-Policy', "frame-ancestors 'none'", false);
        $response->headers->set('Cache-Control', 'no-store, private');

        return $response;
    }
}
