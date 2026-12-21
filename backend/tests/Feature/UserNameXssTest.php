<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Church;
use App\Models\Classe;
use App\Models\Permission;
use App\Models\Stage;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Phase 3 / Phase 6 — stored-XSS regression test for user name fields.
 *
 * What is pinned here
 * -------------------
 * 1. Markup (`<`, `>`) is rejected with HTTP 422 on every write path that
 *    accepts a `name`, and the error carries a translated message — never the
 *    raw translation key.
 * 2. Legitimate Arabic / English / punctuation text is accepted and stored.
 * 3. C0 control characters (tab, newline, CR) are rejected. A value that is
 *    *only* whitespace is refused by `required` after the framework's
 *    `TrimStrings` middleware blanks it, which is still a refusal, not a
 *    silent acceptance.
 * 4. A URL scheme without markup (`javascript:alert(1)`) is deliberately
 *    accepted: `App\Support\PlainText` documents that output encoding, not
 *    input filtering, is the control for inert text (verified in the browser
 *    rendering tests). This file therefore asserts the documented policy
 *    instead of inventing a contradictory one.
 *
 * Phase 6 note: the previous version of this test authenticated as the General
 * Secretary and expected `POST /users` to create a `member`. Since the General
 * Secretary may only provision servants (pinned in
 * GeneralSecretaryServantCreationTest), every row returned 403 for an
 * authorization reason and the sanitization assertions were never reached.
 * The actor/payload below target a reachable flow so the sanitization contract
 * is actually exercised.
 */
class UserNameXssTest extends TestCase
{
    use RefreshDatabase;

    private const PASSWORD = 'Password@1234';

    private Church $church;

    private Stage $stage;

    private Classe $classe;

    private User $generalSecretary;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PermissionSeeder::class);
        Permission::clearCache();

        $this->church = Church::factory()->create();
        $this->stage = Stage::factory()->forChurch($this->church)->create();
        $this->classe = Classe::factory()->forChurch($this->church)->create(['stage_id' => $this->stage->id]);

        $this->generalSecretary = User::factory()->create([
            'role' => UserRole::Admin,
            'church_id' => $this->church->id,
            'application_status' => 'approved',
            'is_active' => true,
            'email_verified_at' => now(),
            'password' => Hash::make(self::PASSWORD),
        ]);
    }

    private function makeUser(UserRole $role, ?Classe $classe = null): User
    {
        return User::factory()->create([
            'role' => $role,
            'church_id' => $this->church->id,
            'stage_id' => $this->stage->id,
            'class_id' => $classe?->id,
            'application_status' => 'approved',
            'is_active' => true,
            'email_verified_at' => now(),
            'password' => Hash::make(self::PASSWORD),
        ]);
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function namePayloads(): array
    {
        return [
            'plain english' => ['John Doe', 'plain'],
            'apostrophe' => ["O'Brien", 'plain'],
            'simple name' => ['Maryam', 'plain'],
            'trailing spaces' => ['Ibrahim  ', 'plain'],
            'arabic name' => ['محمد', 'plain'],
            'arabic two letters' => ['علي', 'plain'],
            'arabic with space' => ['اسمي اختبار', 'plain'],
            'arabic trailing spaces' => ['قاسم  ', 'plain'],
            'apostrophe second' => ["D'Silva", 'plain'],
            'hyphen' => ['Jean-Pierre', 'plain'],
            'punctuation' => ['Maria da Silva.', 'plain'],
            'mixed script' => ['مينا عادل - St. Mary', 'plain'],

            'script tag' => ['<script>alert(1)</script>', 'markup'],
            'img handler' => ['<img src=x onerror=alert(1)>', 'markup'],
            'svg break-out' => ['"><svg onload=alert(1)>', 'markup'],
            'double bracket' => ['<<div>>', 'markup'],
            'partial script' => ['<<script>', 'markup'],
            'empty tag' => ['< >', 'markup'],

            'tab only' => ["\t", 'control'],
            'newline only' => ["\n", 'control'],

            'inert url scheme' => ['javascript:alert(1)', 'inert_scheme'],
        ];
    }

    #[DataProvider('namePayloads')]
    public function test_name_write_path_enforces_the_plain_text_policy(string $name, string $category): void
    {
        $response = $this->actingAs($this->generalSecretary)
            ->withHeaders(['Accept' => 'application/json'])
            ->postJson('/api/v1/users', [
                'name' => $name,
                'email' => 'xss-'.uniqid().'@example.com',
                'password' => self::PASSWORD,
                'password_confirmation' => self::PASSWORD,
                'role' => UserRole::Servant->value,
                'stage_id' => $this->stage->id,
            ]);

        match ($category) {
            'plain', 'inert_scheme' => $this->assertAccepted($response, $name),
            'markup' => $this->assertRejectedWithPlainTextMessage($response),
            'control' => $this->assertRejected($response),
            default => $this->fail("Unknown category {$category}"),
        };
    }

    /**
     * The framework (TrimStrings) removes surrounding whitespace before
     * validation, so the stored value must equal the trimmed input. Anything
     * else would mean the rule rewrote the value, which the policy forbids.
     */
    private function assertAccepted(TestResponse $response, string $name): void
    {
        $response->assertStatus(201);

        $stored = $response->json('data.name');
        $this->assertIsString($stored);
        $this->assertSame(trim($name), $stored, 'An accepted name must be stored as plain text.');
    }

    private function assertRejected(TestResponse $response): void
    {
        $response->assertStatus(422);
        $response->assertJsonValidationErrors('name');
    }

    /**
     * Markup must be rejected *and* explained with a localized message: a raw
     * key such as `validation.plain_text` in the body is a defect (Phase 6).
     */
    private function assertRejectedWithPlainTextMessage(TestResponse $response): void
    {
        $this->assertRejected($response);

        $errors = $response->json('errors.name');
        $this->assertIsArray($errors);
        $this->assertNotEmpty($errors);

        $message = (string) $errors[0];

        $this->assertNotSame(
            'validation.plain_text',
            $message,
            'The validation message must be translated, not a raw translation key.'
        );
        $this->assertStringContainsStringIgnoringCase('HTML', $message);
    }

    /**
     * Every other write path that accepts a name must reject markup too.
     */
    public function test_markup_is_rejected_on_profile_and_profile_update_request_paths(): void
    {
        $payload = '<img src=x onerror=alert(1)>';

        $servant = $this->makeUser(UserRole::Servant, $this->classe);

        $this->actingAs($servant)
            ->withHeaders(['Accept' => 'application/json'])
            ->putJson('/api/v1/profile', ['name' => $payload])
            ->assertStatus(422)
            ->assertJsonValidationErrors('name');

        $member = $this->makeUser(UserRole::Member, $this->classe);

        $this->actingAs($member)
            ->withHeaders(['Accept' => 'application/json'])
            ->postJson('/api/v1/profile-update-requests', ['name' => $payload])
            ->assertStatus(422)
            ->assertJsonValidationErrors('name');

        $this->actingAs($this->generalSecretary)
            ->withHeaders(['Accept' => 'application/json'])
            ->putJson("/api/v1/users/{$servant->id}", ['name' => $payload])
            ->assertStatus(422)
            ->assertJsonValidationErrors('name');

        // Nothing was persisted: the servant and the member keep their names.
        $this->assertNotSame($payload, $servant->fresh()?->name);
        $this->assertNotSame($payload, $member->fresh()?->name);
        $this->assertDatabaseCount('profile_update_requests', 0);
    }

    /**
     * Arabic content must be accepted end-to-end, not merely pass the rule in
     * isolation: the same request that rejects markup must store Arabic.
     */
    public function test_arabic_name_is_stored_verbatim(): void
    {
        $name = 'مينا عادل';

        $response = $this->actingAs($this->generalSecretary)
            ->withHeaders(['Accept' => 'application/json'])
            ->postJson('/api/v1/users', [
                'name' => $name,
                'email' => 'arabic-'.uniqid().'@example.com',
                'password' => self::PASSWORD,
                'password_confirmation' => self::PASSWORD,
                'role' => UserRole::Servant->value,
                'stage_id' => $this->stage->id,
            ]);

        $response->assertStatus(201);
        $this->assertSame($name, $response->json('data.name'));
    }

    /**
     * The rule's message must exist in both supported locales.
     */
    public function test_plain_text_message_is_translated_in_english_and_arabic(): void
    {
        foreach (['en', 'ar'] as $locale) {
            $message = (string) app('translator')->get(
                'validation.plain_text',
                ['attribute' => 'name'],
                $locale
            );

            $this->assertNotSame('validation.plain_text', $message, "Missing {$locale} translation.");
            $this->assertStringContainsString('name', $message);
        }

        $arabic = (string) app('translator')->get('validation.plain_text', ['attribute' => 'name'], 'ar');
        $this->assertMatchesRegularExpression('/[\x{0600}-\x{06FF}]/u', $arabic, 'Arabic message must contain Arabic script.');
    }
}
