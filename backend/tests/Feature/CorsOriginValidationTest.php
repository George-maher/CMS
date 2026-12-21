<?php

namespace Tests\Feature;

use App\Http\Middleware\CorsPreflightMiddleware;
use Illuminate\Http\Request;
use Tests\TestCase;

/**
 * Regression coverage for CORS origin validation.
 *
 * The allow-list must be compared for exact equality. Prefix matching allowed
 * lookalike origins (e.g. `https://app.example.com.evil.example`) to receive
 * `Access-Control-Allow-Origin` with credentials, which is a cross-origin
 * data-theft boundary violation.
 */
class CorsOriginValidationTest extends TestCase
{
    private const ALLOWED_ORIGIN = 'https://cms-flame-eta.vercel.app';

    private const SECOND_ALLOWED_ORIGIN = 'https://www.example.org';

    protected function setUp(): void
    {
        parent::setUp();

        // Two origins keep Laravel's HandleCors on its dynamic path, so the
        // response echoes an allowed origin only when the request matches.
        config(['cors.allowed_origins' => [self::ALLOWED_ORIGIN, self::SECOND_ALLOWED_ORIGIN]]);
    }

    public function test_exact_allowed_origin_receives_preflight_grant(): void
    {
        $response = $this->withHeaders([
            'Origin' => self::ALLOWED_ORIGIN,
            'Access-Control-Request-Method' => 'POST',
            'Access-Control-Request-Headers' => 'authorization,content-type',
        ])->optionsJson('/api/v1/auth/platform-secure-admin-login');

        // Laravel's HandleCors answers a real browser preflight with 204.
        $response->assertStatus(204)
            ->assertHeader('Access-Control-Allow-Origin', self::ALLOWED_ORIGIN)
            ->assertHeader('Access-Control-Allow-Credentials', 'true');

        $this->assertStringContainsString('POST', (string) $response->headers->get('Access-Control-Allow-Methods'));
        $this->assertStringContainsString('Origin', (string) $response->headers->get('Vary'));
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function disallowedOriginsProvider(): array
    {
        return [
            'lookalike suffix host' => ['https://cms-flame-eta.vercel.app.evil.example'],
            'lookalike prefix host' => ['https://cms-flame-eta.vercel.app.evil.example:443'],
            'unexpected port' => ['https://cms-flame-eta.vercel.app:8443'],
            'unexpected scheme' => ['http://cms-flame-eta.vercel.app'],
            'untrusted subdomain' => ['https://evil.cms-flame-eta.vercel.app'],
            'path appended' => ['https://cms-flame-eta.vercel.app/evil'],
            'trailing slash' => ['https://cms-flame-eta.vercel.app/'],
            'malformed null origin' => ['null'],
            'empty origin' => [''],
            'lookalike domain' => ['https://cms-flame-eta.vercel.app-evil.example'],
        ];
    }

    /**
     * @dataProvider disallowedOriginsProvider
     */
    public function test_disallowed_origins_never_receive_cors_grant(string $origin): void
    {
        $response = $this->withHeaders([
            'Origin' => $origin,
            'Access-Control-Request-Method' => 'POST',
        ])->optionsJson('/api/v1/auth/platform-secure-admin-login');

        // No CORS grant headers may be emitted. The browser therefore blocks
        // the cross-origin request.
        $response->assertHeaderMissing('Access-Control-Allow-Origin');
        $response->assertHeaderMissing('Access-Control-Allow-Credentials');
    }

    public function test_middleware_accepts_exact_allowed_origin(): void
    {
        config(['cors.allowed_origins' => [self::ALLOWED_ORIGIN]]);

        $request = Request::create('/api/v1/test', 'OPTIONS');
        $request->headers->set('Origin', self::ALLOWED_ORIGIN);

        $response = app(CorsPreflightMiddleware::class)->handle(
            $request,
            fn () => response()->json(['passed_through' => true]),
        );

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(self::ALLOWED_ORIGIN, $response->headers->get('Access-Control-Allow-Origin'));
        $this->assertSame('true', $response->headers->get('Access-Control-Allow-Credentials'));
    }

    /**
     * @dataProvider disallowedOriginsProvider
     */
    public function test_middleware_rejects_disallowed_origin_and_passes_through(string $origin): void
    {
        config(['cors.allowed_origins' => [self::ALLOWED_ORIGIN]]);

        $request = Request::create('/api/v1/test', 'OPTIONS');
        $request->headers->set('Origin', $origin);

        $response = app(CorsPreflightMiddleware::class)->handle(
            $request,
            fn () => response()->json(['passed_through' => true]),
        );

        $this->assertSame(
            ['passed_through' => true],
            $response->getData(true),
            'Middleware must pass disallowed origins through without building a CORS preflight response.',
        );
        $this->assertFalse($response->headers->has('Access-Control-Allow-Origin'));
        $this->assertFalse($response->headers->has('Access-Control-Allow-Credentials'));
    }

    public function test_preflight_middleware_does_not_bypass_authentication_on_real_requests(): void
    {
        $response = $this->withHeaders(['Origin' => self::ALLOWED_ORIGIN])
            ->getJson('/api/v1/dashboard/stats');

        $response->assertStatus(401)
            ->assertJson(['success' => false, 'code' => 'UNAUTHORIZED']);
    }

    public function test_untrusted_origin_does_not_receive_cors_headers_on_real_request(): void
    {
        $response = $this->withHeaders(['Origin' => 'https://cms-flame-eta.vercel.app.evil.example'])
            ->getJson('/api/v1/dashboard/stats');

        $response->assertStatus(401)
            ->assertHeaderMissing('Access-Control-Allow-Origin');
    }

    public function test_single_allowed_origin_never_echoes_an_untrusted_origin(): void
    {
        config(['cors.allowed_origins' => [self::ALLOWED_ORIGIN]]);

        $attackerOrigin = 'https://cms-flame-eta.vercel.app.evil.example';
        $response = $this->withHeaders([
            'Origin' => $attackerOrigin,
            'Access-Control-Request-Method' => 'POST',
        ])->optionsJson('/api/v1/auth/platform-secure-admin-login');

        $granted = $response->headers->get('Access-Control-Allow-Origin');
        $this->assertNotSame($attackerOrigin, $granted);
        if ($granted !== null) {
            $this->assertSame(self::ALLOWED_ORIGIN, $granted);
        }
    }

    public function test_options_route_does_not_expose_anonymous_business_data(): void
    {
        $response = $this->withHeaders([
            'Origin' => self::ALLOWED_ORIGIN,
            'Access-Control-Request-Method' => 'GET',
        ])->optionsJson('/api/v1/dashboard/stats');

        $response->assertStatus(204);
        $this->assertStringNotContainsString('users', (string) $response->getContent());
    }
}
