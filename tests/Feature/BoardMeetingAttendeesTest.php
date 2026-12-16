<?php

namespace Tests\Feature;

use App\Models\BoardMember;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class BoardMeetingAttendeesTest extends TestCase
{
    use RefreshDatabase;

    private function boardUrl(string $path): string
    {
        return 'https://theboard.clubhouseoncastell.com'.$path;
    }

    private function member(string $name, string $email, string $status = 'active'): BoardMember
    {
        $member = BoardMember::create([
            'name' => $name,
            'email' => $email,
            'password' => 'SecurePassword123!',
        ]);
        $member->forceFill(['status' => $status])->save();

        return $member->fresh();
    }

    public function test_meeting_list_summarizes_rsvps_and_names_only_who_is_going(): void
    {
        $viewer = $this->member('Viewer', 'viewer@example.test');
        $ada = $this->member('Ada Going', 'ada@example.test');
        $bea = $this->member('Bea Going', 'bea@example.test');
        $cara = $this->member('Cara Going', 'cara@example.test');
        $dee = $this->member('Dee Going', 'dee@example.test');
        $eli = $this->member('Eli Going', 'eli@example.test');
        $maybe = $this->member('Mia Maybe', 'mia@example.test');
        $declined = $this->member('Dan Declined', 'dan@example.test');
        $suspended = $this->member('Zoe Suspended', 'zoe@example.test', 'suspended');

        $meetingId = DB::table('board_meetings')->insertGetId([
            'title' => 'Breakfast',
            'location' => 'The Clubhouse',
            'starts_at' => now()->utc()->addDay(),
            'ends_at' => now()->utc()->addDay()->addHour(),
            'created_by' => $viewer->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $otherId = DB::table('board_meetings')->insertGetId([
            'title' => 'No replies yet',
            'starts_at' => now()->utc()->addDays(2),
            'ends_at' => now()->utc()->addDays(2)->addHour(),
            'created_by' => $viewer->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        foreach ([
            [$ada->id, 'going'],
            [$bea->id, 'going'],
            [$cara->id, 'going'],
            [$dee->id, 'going'],
            [$eli->id, 'going'],
            [$maybe->id, 'maybe'],
            [$declined->id, 'declined'],
            [$suspended->id, 'going'],
            [$viewer->id, 'going'],
        ] as [$memberId, $response]) {
            DB::table('board_meeting_rsvps')->insert([
                'meeting_id' => $meetingId,
                'member_id' => $memberId,
                'response' => $response,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        DB::flushQueryLog();
        DB::enableQueryLog();
        $response = $this->actingAs($viewer, 'board')
            ->getJson($this->boardUrl('/api/meetings'))
            ->assertOk();
        $summaryQueries = collect(DB::getQueryLog())
            ->filter(fn (array $query): bool => str_contains($query['query'], 'board_meeting_rsvps')
                && str_contains($query['query'], 'board_members'))
            ->count();
        $this->assertSame(1, $summaryQueries);

        $meetings = collect($response->json('data'))->keyBy('title');
        $breakfast = $meetings['Breakfast'];
        $this->assertSame(6, $breakfast['attending_count']);
        $this->assertSame(6, $breakfast['rsvp_summary']['going']);
        $this->assertSame(1, $breakfast['rsvp_summary']['maybe']);
        $this->assertSame(1, $breakfast['rsvp_summary']['declined']);
        $this->assertSame(
            ['Ada Going', 'Bea Going', 'Cara Going', 'Dee Going', 'Eli Going', 'Viewer'],
            $breakfast['rsvp_summary']['going_names']
        );
        $this->assertArrayNotHasKey('maybe_names', $breakfast['rsvp_summary']);
        $this->assertArrayNotHasKey('declined_names', $breakfast['rsvp_summary']);
        $encoded = json_encode($breakfast, JSON_THROW_ON_ERROR);
        $this->assertStringNotContainsString('Mia Maybe', $encoded);
        $this->assertStringNotContainsString('Dan Declined', $encoded);
        $this->assertStringNotContainsString('Zoe Suspended', $encoded);
        $this->assertSame('America/Chicago', $breakfast['timezone']);

        $empty = $meetings['No replies yet'];
        $this->assertSame(0, $empty['rsvp_summary']['going']);
        $this->assertSame([], $empty['rsvp_summary']['going_names']);
        $this->assertSame($otherId, $empty['id']);

        $html = $this->get($this->boardUrl('/home'))->assertOk()->getContent();
        $this->assertStringContainsString('function attendeeSummary', $html);
        $this->assertStringContainsString("can't make it", $html);
        $this->assertStringContainsString('attendee-more', $html);
        $this->assertStringContainsString('No RSVPs yet', $html);
    }
}
