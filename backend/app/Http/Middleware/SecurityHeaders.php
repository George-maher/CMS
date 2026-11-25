<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Baseline security headers for API responses.
 *
 * The Docker nginx layer sets these for the SPA bundle, but the API is also
 * deployed behind Railway, where PHP-FPM serves responses directly and no
 * nginx snippet applies. Without this middleware the JSON API answers without
 * `nosniff`, framing and referrer policy — a browser then content-sniffs a
 * crafted upload response, and a response can be framed by a third party.
 *
 * Deliberately no Content-Security-Policy here: these are JSON documents, the
 * SPA's CSP belongs to the document response, and a policy on the API would
 * only risk breaking non-browser clients for no gain.
 */
class SecurityHeaders
{
    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        // Never let a browser re-interpret a JSON body as HTML/JS.
        $response->headers->set('X-Content-Type-Options', 'nosniff');

        // The API is not a document; it must never be framed.
        $response->headers->set('X-Frame-Options', 'DENY');

        // Tokens are carried in the Authorization header, never the URL, but
        // keep referrers from leaking API paths to third parties anyway.
        $response->headers->set('Referrer-Policy', 'strict-origin-when-cross-origin');

        // The API itself needs no device capabilities.
        $response->headers->set(
            'Permissions-Policy',
            'camera=(), microphone=(), geolocation=(), payment=(), interest-cohort=()',
        );

        $response->headers->set('X-Permitted-Cross-Domain-Policies', 'none');

        // Only meaningful (and only honoured) over TLS. TrustProxies makes
        // isSecure() see the forwarded scheme on Railway/nginx.
        if ($request->isSecure()) {
            $response->headers->set('Strict-Transport-Security', 'max-age=31536000; includeSubDomains');
        }

        return $response;
    }
}
