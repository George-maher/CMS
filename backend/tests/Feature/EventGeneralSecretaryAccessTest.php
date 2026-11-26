<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Church;
use App\Models\Event;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class EventGeneralSecretaryAccessTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
    }

    /** General Secretary = admin OR assistant_admin */
    private const GS_ROLES = [
        UserRole::Admin->value,
        UserRole::AssistantAdmin->value,
    ];

    /** @return array<string, mixed> */
    private function authHeaders(string $role): array
    {
        $church = Church::factory()->create();
        $user = User::factory()->create([
            'role' => $role,
            'church_id' => $church->id,
            'application_status' => 'approved',
            'email_verified_at' => now(),
            'password' => bcrypt('password'),
        ]);

        $token = $this->postJson('/api/v1/auth/login', [
            'email' => $user->email,
            'password' => 'password',
        ])->assertStatus(200)->json('data.token');

        return ['Authorization' => 'Bearer '.$token];
    }

    /**
     * The General Secretary must receive 403 Forbidden on every event endpoint.
     * This is the single source of truth: the backend rejects all event
     * operations for GS roles, regardless of navigation visibility.
     */
    public function test_admin_cannot_list_events(): void
    {
        $headers = $this->authHeaders(UserRole::Admin->value);

        $this->withHeaders($headers)
            ->getJson('/api/v1/events')
            ->assertStatus(403);
    }

    public function test_assistant_admin_cannot_list_events(): void
    {
        $headers = $this->authHeaders(UserRole::AssistantAdmin->value);

        $this->withHeaders($headers)
            ->getJson('/api/v1/events')
            ->assertStatus(403);
    }

    public function test_admin_cannot_create_event(): void
    {
        $headers = $this->authHeaders(UserRole::Admin->value);

        $this->withHeaders($headers)
            ->postJson('/api/v1/events', [
                'name' => 'Test Event',
                'type' => 'service',
                'is_active' => true,
            ])->assertStatus(403);
    }

    public function test_assistant_admin_cannot_create_event(): void
    {
        $headers = $this->authHeaders(UserRole::AssistantAdmin->value);

        $this->withHeaders($headers)
            ->postJson('/api/v1/events', [
                'name' => 'Test Event',
                'type' => 'service',
                'is_active' => true,
            ])->assertStatus(403);
    }

    public function test_admin_cannot_show_event(): void
    {
        $event = Event::factory()->create();

        $headers = $this->authHeaders(UserRole::Admin->value);

        $this->withHeaders($headers)
            ->getJson('/api/v1/events/'.$event->id)
            ->assertStatus(403);
    }

    public function test_assistant_admin_cannot_show_event(): void
    {
        $event = Event::factory()->create();

        $headers = $this->authHeaders(UserRole::AssistantAdmin->value);

        $this->withHeaders($headers)
            ->getJson('/api/v1/events/'.$event->id)
            ->assertStatus(403);
    }

    public function test_admin_cannot_update_event(): void
    {
        $event = Event::factory()->create();

        $headers = $this->authHeaders(UserRole::Admin->value);

        $this->withHeaders($headers)
            ->putJson('/api/v1/events/'.$event->id, ['name' => 'Hacked'])
            ->assertStatus(403);
    }

    public function test_assistant_admin_cannot_update_event(): void
    {
        $event = Event::factory()->create();

        $headers = $this->authHeaders(UserRole::AssistantAdmin->value);

        $this->withHeaders($headers)
            ->putJson('/api/v1/events/'.$event->id, ['name' => 'Hacked'])
            ->assertStatus(403);
    }

    public function test_admin_cannot_delete_event(): void
    {
        $event = Event::factory()->create();

        $headers = $this->authHeaders(UserRole::Admin->value);

        $this->withHeaders($headers)
            ->deleteJson('/api/v1/events/'.$event->id)
            ->assertStatus(403);
    }

    public function test_assistant_admin_cannot_delete_event(): void
    {
        $event = Event::factory()->create();

        $headers = $this->authHeaders(UserRole::AssistantAdmin->value);

        $this->withHeaders($headers)
            ->deleteJson('/api/v1/events/'.$event->id)
            ->assertStatus(403);
    }

    public function test_admin_cannot_manage_registrations(): void
    {
        $event = Event::factory()->create();

        $headers = $this->authHeaders(UserRole::Admin->value);

        $this->withHeaders($headers)
            ->getJson('/api/v1/events/'.$event->id.'/registrations')
            ->assertStatus(403);
    }

    public function test_assistant_admin_cannot_manage_registrations(): void
    {
        $event = Event::factory()->create();

        $headers = $this->authHeaders(UserRole::AssistantAdmin->value);

        $this->withHeaders($headers)
            ->getJson('/api/v1/events/'.$event->id.'/registrations')
            ->assertStatus(403);
    }

    public function test_admin_cannot_manage_payments(): void
    {
        $event = Event::factory()->create();

        $headers = $this->authHeaders(UserRole::Admin->value);

        $this->withHeaders($headers)
            ->getJson('/api/v1/events/'.$event->id.'/payments')
            ->assertStatus(403);
    }

    public function test_assistant_admin_cannot_manage_payments(): void
    {
        $event = Event::factory()->create();

        $headers = $this->authHeaders(UserRole::AssistantAdmin->value);

        $this->withHeaders($headers)
            ->getJson('/api/v1/events/'.$event->id.'/payments')
            ->assertStatus(403);
    }

    public function test_admin_cannot_manage_reports(): void
    {
        $event = Event::factory()->create();

        $headers = $this->authHeaders(UserRole::Admin->value);

        $this->withHeaders($headers)
            ->getJson('/api/v1/events/'.$event->id.'/dashboard')
            ->assertStatus(403);
    }

    public function test_assistant_admin_cannot_manage_reports(): void
    {
        $event = Event::factory()->create();

        $headers = $this->authHeaders(UserRole::AssistantAdmin->value);

        $this->withHeaders($headers)
            ->getJson('/api/v1/events/'.$event->id.'/dashboard')
            ->assertStatus(403);
    }

    public function test_admin_cannot_access_schedule_speakers(): void
    {
        $event = Event::factory()->create();

        $headers = $this->authHeaders(UserRole::Admin->value);

        $this->withHeaders($headers)
            ->getJson('/api/v1/events/'.$event->id.'/sessions')
            ->assertStatus(403);
    }

    public function test_assistant_admin_cannot_access_schedule_speakers(): void
    {
        $event = Event::factory()->create();

        $headers = $this->authHeaders(UserRole::AssistantAdmin->value);

        $this->withHeaders($headers)
            ->getJson('/api/v1/events/'.$event->id.'/sessions')
            ->assertStatus(403);
    }

    public function test_admin_cannot_access_storage_upload(): void
    {
        $headers = $this->authHeaders(UserRole::Admin->value);

        $this->withHeaders($headers)
            ->postJson('/api/v1/storage/upload-event-image', [
                'name' => 'test.jpg',
            ])->assertStatus(403);
    }

    public function test_assistant_admin_cannot_access_storage_upload(): void
    {
        $headers = $this->authHeaders(UserRole::AssistantAdmin->value);

        $this->withHeaders($headers)
            ->postJson('/api/v1/storage/upload-event-image', [
                'name' => 'test.jpg',
            ])->assertStatus(403);
    }
}
