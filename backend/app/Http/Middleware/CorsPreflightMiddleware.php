<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class CorsPreflightMiddleware
{
    /**
     * Handle incoming request.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        // Only handle OPTIONS preflight requests for API paths
        if ($request->method() !== 'OPTIONS' || ! $request->is('api/*')) {
            return /** @var Response */ $next($request);
        }

        $origin = $request->headers->get('Origin');

        // Check if origin is in the allowed list
        $allowedOrigins = config('cors.allowed_origins', []);
        $isAllowedOrigin = false;

        if (is_array($allowedOrigins) && $origin !== null) {
            // Exact match
            if (in_array($origin, $allowedOrigins, true)) {
                $isAllowedOrigin = true;
            }
            // Check if origin starts with any allowed origin (for subdomains)
            foreach ($allowedOrigins as $allowed) {
                /** @var string $allowed */
                if (str_starts_with($origin, $allowed)) {
                    $isAllowedOrigin = true;
                    break;
                }
            }
        }

        // If origin is not allowed, pass through to the router
        // (the router will return 404 without CORS, and the browser will block)
        if (! $isAllowedOrigin) {
            return /** @var Response */ $next($request);
        }

        // Origin is allowed — build CORS response for the preflight
        $allowedMethods = config('cors.allowed_methods', ['*']);
        if ($allowedMethods === '*' || (is_array($allowedMethods) && count($allowedMethods) === 1 && $allowedMethods[0] === '*')) {
            $allowedMethods = 'POST, OPTIONS, GET, PUT, PATCH, DELETE';
        }

        $allowedHeaders = config('cors.allowed_headers', ['*']);
        if ($allowedHeaders === '*' || (is_array($allowedHeaders) && count($allowedHeaders) === 1 && $allowedHeaders[0] === '*')) {
            $allowedHeaders = 'Authorization, Content-Type, X-Requested-With, Accept, Origin, X-CSRF-TOKEN';
        }

        $supportsCredentials = config('cors.supports_credentials', false);

        $response = new JsonResponse([
            'success' => true,
        ], 200);

        // Set Access-Control-Allow-Origin to the specific origin (never * when credentials are supported)
        $response->headers->set('Access-Control-Allow-Origin', $origin);

        // Set allowed methods — normalize to comma-separated string
        $methods = is_array($allowedMethods) ? $allowedMethods : [$allowedMethods];
        /** @phpstan-ignore argument.type */
        $methodsString = implode(', ', $methods);
        $response->headers->set('Access-Control-Allow-Methods', $methodsString);

        // Set allowed headers — normalize to comma-separated string
        $headers = is_array($allowedHeaders) ? $allowedHeaders : [$allowedHeaders];
        /** @phpstan-ignore argument.type */
        $headersString = implode(', ', $headers);
        $response->headers->set('Access-Control-Allow-Headers', $headersString);

        // Set credentials flag only if both config enables it AND origin is allowed
        if ($supportsCredentials) {
            $response->headers->set('Access-Control-Allow-Credentials', 'true');
        }

        // Set Vary header for proper cache behavior
        $response->headers->set('Vary', 'Origin', false);

        return $response;
    }
}
