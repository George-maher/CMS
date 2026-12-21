<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Church;
use App\Models\Event;
use App\Models\EventAccommodation;
use App\Models\EventBus;
use App\Models\EventBusSheet;
use App\Models\EventPayment;
use App\Models\EventRegistration;
use App\Models\EventRoom;
use App\Models\EventRoomCell;
use App\Models\EventSession;
use App\Models\EventSpeaker;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Tenant column regression for the event child tables (audit `D-1`).
 *
 * Before this change the nine tables below had no `church_id`, so they could
 * only be scoped by joining `events`. `EventRegistration::find($id)` and
 * `EventPayment::find($id)` were therefore cross-tenant by construction, and
 * isolation depended on every caller starting from a scoped `Event`.
 *
 * Two properties are asserted here:
 *
 *  1. Every row derives its tenant from its parent, even with no authenticated
 *     actor (factories, seeders, queue workers) — a row can never exist with an
 *     unknown tenant.
 *  2. A direct key lookup is filtered by `ChurchScope`, so an authenticated
 *     principal in church B cannot resolve a church-A row by id.
 *
 * Each isolation assertion is paired with the platform-admin control, so a
 * blanket-deny (or a scope that hides everything) cannot make this pass.
 */
class EventTenantIsolationTest extends TestCase
{
    use RefreshDatabase;

    public function test_child_rows_derive_church_id_from_their_parent(): void
    {
        $church = Church::factory()->create();
        $event = Event::factory()->create(['church_id' => $church->id]);
        $member = User::factory()->create([
            'role' => UserRole::Member,
            'church_id' => $church->id,
        ]);

        $session = EventSession::create(['event_id' => $event->id, 'title' => 'Opening']);
        $speaker = EventSpeaker::create(['event_id' => $event->id, 'name' => 'Speaker']);
        $bus = EventBus::create(['event_id' => $event->id, 'bus_number' => 'A1', 'capacity' => 40]);
        $registration = EventRegistration::factory()->create([
            'event_id' => $event->id,
            'user_id' => $member->id,
        ]);
        $payment = EventPayment::create([
            'registration_id' => $registration->id,
            'amount' => 100,
            'method' => 'cash',
            'paid_at' => now(),
        ]);
        $room = EventRoom::create([
            'event_id' => $event->id,
            'room_number' => 1,
            'capacity' => 4,
            'member_capacity' => 2,
        ]);
        $cell = EventRoomCell::create(['room_id' => $room->id, 'cell_number' => 1, 'type' => 'member']);
        $accommodation = EventAccommodation::create([
            'registration_id' => $registration->id,
            'cell_id' => $cell->id,
        ]);
        $busSheet = EventBusSheet::create([
            'registration_id' => $registration->id,
            'bus_id' => $bus->id,
        ]);

        foreach (compact('session', 'speaker', 'bus', 'registration', 'payment', 'room', 'cell', 'accommodation', 'busSheet') as $name => $row) {
            $this->assertSame(
                $church->id,
                $row->church_id,
                "{$name} did not inherit church_id from its parent."
            );
        }
    }

    public function test_registration_and_payment_are_not_readable_from_another_church(): void
    {
        [$churchA, $registrationA, $paymentA] = $this->makeRegistrationFixture();

        $adminB = User::factory()->create([
            'role' => UserRole::Admin,
            'church_id' => Church::factory()->create()->id,
        ]);

        $this->actingAs($adminB);

        $this->assertNull(
            EventRegistration::find($registrationA->id),
            'A church admin resolved a registration belonging to another church.'
        );
        $this->assertNull(
            EventPayment::find($paymentA->id),
            'A church admin resolved a payment belonging to another church.'
        );
    }

    public function test_same_church_admin_still_reads_their_own_rows(): void
    {
        [$churchA, $registrationA, $paymentA] = $this->makeRegistrationFixture();

        $adminA = User::factory()->create([
            'role' => UserRole::Admin,
            'church_id' => $churchA->id,
        ]);

        $this->actingAs($adminA);

        $this->assertNotNull(
            EventRegistration::find($registrationA->id),
            'A church admin lost access to their own registration.'
        );
        $this->assertNotNull(
            EventPayment::find($paymentA->id),
            'A church admin lost access to their own payment.'
        );
    }

    public function test_platform_admin_keeps_cross_tenant_visibility(): void
    {
        [, $registrationA] = $this->makeRegistrationFixture();

        $platformAdmin = User::factory()->create([
            'role' => UserRole::PlatformAdmin,
            'church_id' => null,
        ]);

        $this->actingAs($platformAdmin);

        $this->assertNotNull(
            EventRegistration::find($registrationA->id),
            'The platform admin lost the intentional global visibility.'
        );
    }

    public function test_authenticated_user_without_church_fails_closed(): void
    {
        [, $registrationA] = $this->makeRegistrationFixture();

        // An approved non-platform principal with no church must not resolve
        // any tenant row (AUD-0004).
        $scopeless = User::factory()->create([
            'role' => UserRole::Admin,
            'church_id' => null,
        ]);

        $this->actingAs($scopeless);

        $this->assertNull(
            EventRegistration::find($registrationA->id),
            'A church-less principal resolved a tenant-scoped registration.'
        );
    }

    /**
     * @return array{0: Church, 1: EventRegistration, 2: EventPayment}
     */
    private function makeRegistrationFixture(): array
    {
        $church = Church::factory()->create();
        $event = Event::factory()->create(['church_id' => $church->id]);
        $member = User::factory()->create([
            'role' => UserRole::Member,
            'church_id' => $church->id,
        ]);

        $registration = EventRegistration::factory()->create([
            'event_id' => $event->id,
            'user_id' => $member->id,
        ]);

        $payment = EventPayment::create([
            'registration_id' => $registration->id,
            'amount' => 50,
            'method' => 'cash',
            'paid_at' => now(),
        ]);

        return [$church, $registration, $payment];
    }
}
