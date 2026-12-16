<?php

namespace Tests\Feature;

use App\Models\BoardMember;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class BoardMeetingTimeTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function boardUrl(string $path): string
    {
        return 'https://nbtx.club'.$path;
    }

    private function admin(): BoardMember
    {
        $admin = BoardMember::create([
            'name' => 'Time Admin',
            'email' => 'time-admin@example.test',
            'password' => 'SecurePassword123!',
        ]);
        $admin->forceFill(['status' => 'active', 'role' => 'admin'])->save();

        return $admin;
    }

    public function test_create_edit_and_display_round_trip_in_central_time(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-16 12:00:00', 'America/Chicago'));
        $admin = $this->admin();
        $member = BoardMember::create([
            'name' => 'Time Member',
            'email' => 'time-notify@example.test',
            'password' => 'SecurePassword123!',
        ]);
        $member->forceFill(['status' => 'active'])->save();

        $created = $this->actingAs($admin, 'board')->postJson($this->boardUrl('/api/meetings'), [
            'title' => 'Summer breakfast',
            'location' => 'New Braunfels',
            'starts_at' => '2027-07-15T14:30',
            'ends_at' => '2027-07-15T15:30',
        ])->assertCreated();

        $meetingId = $created->json('id');
        $this->assertDatabaseHas('board_meetings', [
            'id' => $meetingId,
            'starts_at' => '2027-07-15 19:30:00',
            'ends_at' => '2027-07-15 20:30:00',
        ]);

        $this->actingAs($admin, 'board')->getJson($this->boardUrl('/api/meetings'))
            ->assertOk()
            ->assertJsonPath('data.0.id', $meetingId)
            ->assertJsonPath('data.0.timezone', 'America/Chicago')
            ->assertJsonPath('data.0.starts_at', '2027-07-15T19:30:00Z')
            ->assertJsonPath('data.0.ends_at', '2027-07-15T20:30:00Z')
            ->assertJsonPath('data.0.starts_at_local', '2027-07-15T14:30')
            ->assertJsonPath('data.0.ends_at_local', '2027-07-15T15:30')
            ->assertJsonPath('data.0.starts_at_display', 'Jul 15, 2027, 2:30 PM CDT')
            ->assertJsonPath('data.0.ends_at_display', 'Jul 15, 2027, 3:30 PM CDT');

        $this->assertDatabaseHas('board_notifications', [
            'category' => 'meetings',
            'title' => 'New Board meeting: Summer breakfast',
            'body' => 'Jul 15, 2027, 2:30 PM CDT · New Braunfels',
        ]);

        $this->actingAs($admin, 'board')->patchJson($this->boardUrl('/api/meetings/'.$meetingId), [
            'title' => 'Winter breakfast',
            'location' => 'New Braunfels',
            'starts_at' => '2027-01-20T09:00',
            'ends_at' => '2027-01-20T10:15',
        ])->assertOk()
            ->assertJsonPath('starts_at_local', '2027-01-20T09:00')
            ->assertJsonPath('ends_at_local', '2027-01-20T10:15')
            ->assertJsonPath('starts_at_display', 'Jan 20, 2027, 9:00 AM CST')
            ->assertJsonPath('ends_at_display', 'Jan 20, 2027, 10:15 AM CST')
            ->assertJsonPath('starts_at', '2027-01-20T15:00:00Z');

        $this->assertDatabaseHas('board_meetings', [
            'id' => $meetingId,
            'title' => 'Winter breakfast',
            'starts_at' => '2027-01-20 15:00:00',
            'ends_at' => '2027-01-20 16:15:00',
        ]);

        $this->actingAs($admin, 'board')->getJson($this->boardUrl('/api/meetings'))
            ->assertOk()
            ->assertJsonPath('data.0.starts_at_display', 'Jan 20, 2027, 9:00 AM CST')
            ->assertJsonPath('data.0.starts_at_local', '2027-01-20T09:00');
    }

    public function test_browser_utc_iso_instants_display_in_central_time(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-16 12:00:00', 'America/Chicago'));
        $admin = $this->admin();

        $created = $this->actingAs($admin, 'board')->postJson($this->boardUrl('/api/meetings'), [
            'title' => 'Offset breakfast',
            'starts_at' => '2027-07-15T19:30:00.000Z',
            'ends_at' => '2027-07-15T20:30:00.000Z',
        ])->assertCreated();

        $this->assertDatabaseHas('board_meetings', [
            'id' => $created->json('id'),
            'starts_at' => '2027-07-15 19:30:00',
            'ends_at' => '2027-07-15 20:30:00',
        ]);

        $this->actingAs($admin, 'board')->getJson($this->boardUrl('/api/meetings'))
            ->assertOk()
            ->assertJsonPath('data.0.starts_at_local', '2027-07-15T14:30')
            ->assertJsonPath('data.0.starts_at_display', 'Jul 15, 2027, 2:30 PM CDT');
    }

    public function test_members_cannot_edit_meetings(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-16 12:00:00', 'America/Chicago'));
        $admin = $this->admin();
        $member = BoardMember::create([
            'name' => 'Time Member',
            'email' => 'time-member@example.test',
            'password' => 'SecurePassword123!',
        ]);
        $member->forceFill(['status' => 'active'])->save();
        $meetingId = $this->actingAs($admin, 'board')->postJson($this->boardUrl('/api/meetings'), [
            'title' => 'Owners lunch',
            'starts_at' => '2027-07-15T14:30',
            'ends_at' => '2027-07-15T15:30',
        ])->json('id');

        $this->actingAs($member, 'board')->patchJson($this->boardUrl('/api/meetings/'.$meetingId), [
            'title' => 'Changed',
            'starts_at' => '2027-07-15T16:00',
            'ends_at' => '2027-07-15T17:00',
        ])->assertForbidden();

        $this->assertDatabaseHas('board_meetings', [
            'id' => $meetingId,
            'title' => 'Owners lunch',
            'starts_at' => '2027-07-15 19:30:00',
        ]);
    }
}
