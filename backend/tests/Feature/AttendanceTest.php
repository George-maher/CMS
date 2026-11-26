<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\AttendanceContext;
use App\Models\Classe;
use App\Models\Permission;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class AttendanceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PermissionSeeder::class);
        Permission::clearCache();
    }

    public function test_servant_can_record_attendance_for_member(): void
    {
        $classe = Classe::factory()->create();
        $servant = User::factory()->create([
            'role' => UserRole::Servant,
            'church_id' => $classe->church_id,
            'class_id' => $classe->id,
        ]);
        $context = AttendanceContext::factory()->create([
            'church_id' => $classe->church_id,
            'created_by' => $servant->id,
        ]);
        $member = User::factory()->create([
            'role' => UserRole::Member,
            'church_id' => $classe->church_id,
            'class_id' => $classe->id,
            'attendance_qr_token' => User::generateAttendanceQrToken(),
        ]);

        $token = $servant->createToken('test', [$servant->role->value])->plainTextToken;

        $response = $this->withHeader('Authorization', "Bearer $token")
            ->postJson('/api/v1/attendances/record', [
                'qr_token' => $member->attendance_qr_token,
                'attendance_context_id' => $context->id,
            ]);

        $response->assertStatus(201)
            ->assertJsonPath('data.attendance.user.id', $member->id);
    }

    public function test_duplicate_attendance_same_day_is_rejected(): void
    {
        $classe = Classe::factory()->create();
        $servant = User::factory()->create([
            'role' => UserRole::Servant,
            'church_id' => $classe->church_id,
            'class_id' => $classe->id,
        ]);
        $context = AttendanceContext::factory()->create([
            'church_id' => $classe->church_id,
            'created_by' => $servant->id,
        ]);
        $member = User::factory()->create([
            'role' => UserRole::Member,
            'church_id' => $classe->church_id,
            'class_id' => $classe->id,
            'attendance_qr_token' => User::generateAttendanceQrToken(),
        ]);

        $token = $servant->createToken('test', [$servant->role->value])->plainTextToken;

        $this->withHeader('Authorization', "Bearer $token")
            ->postJson('/api/v1/attendances/record', [
                'qr_token' => $member->attendance_qr_token,
                'attendance_context_id' => $context->id,
            ])->assertStatus(201);

        $response = $this->withHeader('Authorization', "Bearer $token")
            ->postJson('/api/v1/attendances/record', [
                'qr_token' => $member->attendance_qr_token,
                'attendance_context_id' => $context->id,
            ]);

        $response->assertStatus(422);
    }

    public function test_member_cannot_record_attendance(): void
    {
        $member = User::factory()->create(['role' => UserRole::Member]);

        $token = $member->createToken('test', [$member->role->value])->plainTextToken;

        $response = $this->withHeader('Authorization', "Bearer $token")
            ->postJson('/api/v1/attendances/record', [
                'qr_token' => 'some-token',
            ]);

        $response->assertStatus(403);
    }

    public function test_duplicate_attendance_awards_points_only_once(): void
    {
        [$servant, $member, $context] = $this->attendanceFixtures();

        $token = $servant->createToken('test', [$servant->role->value])->plainTextToken;

        $this->withHeader('Authorization', "Bearer $token")
            ->postJson('/api/v1/attendances/record', [
                'qr_token' => $member->attendance_qr_token,
                'attendance_context_id' => $context->id,
            ])->assertStatus(201)
            ->assertJsonPath('data.points_earned', 5);

        $this->withHeader('Authorization', "Bearer $token")
            ->postJson('/api/v1/attendances/record', [
                'qr_token' => $member->attendance_qr_token,
                'attendance_context_id' => $context->id,
            ])->assertStatus(422);

        $this->assertSame(1, DB::table('attendances')->where('user_id', $member->id)->count());
        $this->assertSame(1, DB::table('points')->where('user_id', $member->id)->count());
        $this->assertSame(5, (int) DB::table('points')->where('user_id', $member->id)->value('points'));
    }

    public function test_qr_and_member_id_paths_share_the_duplicate_guard(): void
    {
        [$servant, $member, $context] = $this->attendanceFixtures(memberId: 'MEM-0001');

        $token = $servant->createToken('test', [$servant->role->value])->plainTextToken;

        $this->withHeader('Authorization', "Bearer $token")
            ->postJson('/api/v1/attendances/record', [
                'qr_token' => $member->attendance_qr_token,
                'attendance_context_id' => $context->id,
            ])->assertStatus(201);

        // Confirming the same member through the manual-search endpoint must hit
        // the same guard: the two entry points must never produce two rows.
        $this->withHeader('Authorization', "Bearer $token")
            ->postJson('/api/v1/attendances/record-by-member-id', [
                'member_id' => 'MEM-0001',
                'attendance_context_id' => $context->id,
            ])->assertStatus(422);

        $this->assertSame(1, DB::table('attendances')->where('user_id', $member->id)->count());
        $this->assertSame(1, DB::table('points')->where('user_id', $member->id)->count());
    }

    public function test_a_different_context_on_the_same_day_is_a_separate_attendance(): void
    {
        [$servant, $member, $context] = $this->attendanceFixtures();
        $secondContext = AttendanceContext::factory()->create([
            'church_id' => $member->church_id,
            'created_by' => $servant->id,
        ]);

        $token = $servant->createToken('test', [$servant->role->value])->plainTextToken;

        foreach ([$context->id, $secondContext->id] as $contextId) {
            $this->withHeader('Authorization', "Bearer $token")
                ->postJson('/api/v1/attendances/record', [
                    'qr_token' => $member->attendance_qr_token,
                    'attendance_context_id' => $contextId,
                ])->assertStatus(201);
        }

        $this->assertSame(2, DB::table('attendances')->where('user_id', $member->id)->count());
        $this->assertSame(2, DB::table('points')->where('user_id', $member->id)->count());
    }

    /**
     * @return array{0: User, 1: User, 2: AttendanceContext}
     */
    private function attendanceFixtures(?string $memberId = null): array
    {
        $classe = Classe::factory()->create();
        $servant = User::factory()->create([
            'role' => UserRole::Servant,
            'church_id' => $classe->church_id,
            'class_id' => $classe->id,
        ]);
        $context = AttendanceContext::factory()->create([
            'church_id' => $classe->church_id,
            'created_by' => $servant->id,
        ]);
        $member = User::factory()->create([
            'role' => UserRole::Member,
            'church_id' => $classe->church_id,
            'class_id' => $classe->id,
            'member_id' => $memberId,
            'attendance_qr_token' => User::generateAttendanceQrToken(),
        ]);

        return [$servant, $member, $context];
    }
}
