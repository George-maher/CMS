<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Http\Middleware\RoleMiddleware;
use App\Models\User;
use App\Traits\ApiResponseTrait;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use SplFileInfo;
use Symfony\Component\Finder\Finder;
use Tests\TestCase;

/**
 * B-1: `ApiResponseTrait` existed but was bypassed by 354 hand-written
 * `response()->json()` calls. Every controller inherited it and exactly one
 * used it, so the "standard" response shape was whatever the last developer
 * typed.
 *
 * These tests lock the contract in two directions:
 *   1. structural — no controller or middleware may hand-roll a JSON body
 *      again (the regression that reopens B-1), and
 *   2. behavioural — the envelope actually carries `success`/`message` and
 *      does not drop payload keys.
 */
class ApiResponseContractTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Every controller and middleware must go through the trait; a hand-rolled
     * `response()->json()` is exactly how B-1 reopened last time.
     */
    public function test_controllers_and_middleware_do_not_hand_roll_json_responses(): void
    {
        $paths = [
            'controller' => base_path('app/Http/Controllers'),
            'module controller' => base_path('app/Modules'),
            'middleware' => base_path('app/Http/Middleware'),
        ];

        foreach ($paths as $label => $path) {
            $offenders = [];

            /** @var SplFileInfo $file */
            foreach (Finder::create()->files()->in($path)->name('*.php') as $file) {
                $contents = (string) file_get_contents($file->getPathname());

                if (str_contains($contents, 'response()->json(')) {
                    $offenders[] = $file->getFilename();
                }
            }

            $this->assertSame(
                [],
                $offenders,
                "These {$label} files bypass ApiResponseTrait with response()->json(). "
                .'Use $this->success()/created()/error()/notFound()/forbidden()/unauthorized()/'
                .'validationError()/paginated()/respondWithPayload() instead.',
            );
        }
    }

    public function test_success_responses_carry_the_standard_envelope(): void
    {
        /** @var User $user */
        $user = User::factory()->create(['role' => UserRole::Member]);

        $response = $this->actingAs($user, 'sanctum')->getJson('/api/v1/auth/me');

        $response->assertOk();
        $this->assertTrue($response->json('success'));
        $this->assertIsString($response->json('message'));
        $this->assertNotNull($response->json('data'));
    }

    public function test_role_middleware_denials_use_the_same_envelope_as_exceptions(): void
    {
        /** @var User $user */
        $user = User::factory()->create(['role' => UserRole::Member]);

        $request = Request::create('/api/v1/anything', 'GET');
        $request->setUserResolver(static fn (): User => $user);

        $response = (new RoleMiddleware)->handle(
            $request,
            static fn () => response()->json(['should' => 'not run']),
            UserRole::PlatformAdmin->value,
        );

        $this->assertSame(403, $response->getStatusCode());

        /** @var array<string, mixed> $body */
        $body = json_decode((string) $response->getContent(), true);

        $this->assertSame(['success', 'message', 'code'], array_keys($body));
        $this->assertFalse($body['success']);
        $this->assertSame('FORBIDDEN', $body['code']);
    }

    public function test_respond_with_payload_preserves_domain_keys_and_adds_the_envelope(): void
    {
        $subject = new class
        {
            use ApiResponseTrait;

            /** @param array<string, mixed> $payload */
            public function make(array $payload, int $status = 200): JsonResponse
            {
                return $this->respondWithPayload($payload, $status);
            }
        };

        /** @var array<string, mixed> $body */
        $body = json_decode((string) $subject->make([
            'data' => ['id' => 1],
            'count' => 7,
            'meta' => ['current_page' => 1],
        ])->getContent(), true);

        $this->assertSame(['success', 'message', 'data', 'count', 'meta'], array_keys($body));
        $this->assertTrue($body['success']);
        $this->assertSame('Success.', $body['message']);
        $this->assertSame(7, $body['count']);
        $this->assertSame(['id' => 1], $body['data']);
    }

    public function test_respond_with_payload_lets_the_payload_override_the_default_message(): void
    {
        $subject = new class
        {
            use ApiResponseTrait;

            /** @param array<string, mixed> $payload */
            public function make(array $payload, int $status = 200): JsonResponse
            {
                return $this->respondWithPayload($payload, $status);
            }
        };

        $response = $subject->make(['message' => 'Uploaded.', 'url' => 'https://example.test/a.png'], 201);

        /** @var array<string, mixed> $body */
        $body = json_decode((string) $response->getContent(), true);

        $this->assertSame(201, $response->getStatusCode());
        $this->assertSame('Uploaded.', $body['message']);
        $this->assertSame('https://example.test/a.png', $body['url']);
        $this->assertTrue($body['success']);
    }
}
