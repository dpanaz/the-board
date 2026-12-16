<?php

namespace App\Http\Controllers\Board;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use App\Support\BoardNotifications;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class BoardMeetingController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $this->useUtcSession();
        $memberId = $request->user('board')->id;
        $meetings = DB::table('board_meetings as m')
            ->leftJoin('board_meeting_rsvps as r', function ($join) use ($memberId): void {
                $join->on('r.meeting_id', '=', 'm.id')->where('r.member_id', '=', $memberId);
            })
            ->where('m.ends_at', '>=', now()->utc()->subDay())
            ->select('m.id', 'm.title', 'm.description', 'm.location', 'm.starts_at', 'm.ends_at', 'r.response as my_rsvp')
            ->orderBy('m.starts_at')
            ->paginate(30);

        $summaries = $this->attendeeSummaries(collect($meetings->items())->pluck('id'));

        $meetings->through(function (object $meeting) use ($summaries): object {
            $summary = $summaries[(int) $meeting->id] ?? $this->emptyAttendeeSummary();
            $meeting->attending_count = $summary['going'];
            $meeting->rsvp_summary = $summary;
            $meeting->starts_at_display = $this->centralDisplay($meeting->starts_at);
            $meeting->ends_at_display = $this->centralDisplay($meeting->ends_at);
            $meeting->starts_at_local = $this->centralInput($meeting->starts_at);
            $meeting->ends_at_local = $this->centralInput($meeting->ends_at);
            $meeting->timezone = 'America/Chicago';
            $meeting->starts_at = $this->utcIso($meeting->starts_at);
            $meeting->ends_at = $this->utcIso($meeting->ends_at);

            return $meeting;
        });

        return response()->json($meetings);
    }

    public function store(Request $request): JsonResponse
    {
        $this->useUtcSession();
        abort_unless(in_array($request->user('board')->role, ['admin', 'super_admin'], true), 403);
        $data = $request->validate([
            'title' => ['required', 'string', 'max:180'],
            'description' => ['nullable', 'string', 'max:5000'],
            'location' => ['nullable', 'string', 'max:255'],
            'starts_at' => ['required', 'date', 'after:now'],
            'ends_at' => ['required', 'date', 'after:starts_at'],
        ]);
        // MySQL DATETIME does not accept ISO 8601 values such as 2026-11-24T22:41:00.000Z.
        // Normalize both timestamps to UTC SQL datetime strings before inserting.
        $data = $this->normalizeMeeting($data);

        $id = DB::table('board_meetings')->insertGetId([
            ...$data,
            'created_by' => $request->user('board')->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        BoardNotifications::insertMany(
            DB::table('board_members')->where('status', 'active')->where('id', '!=', $request->user('board')->id)->pluck('id'),
            'meetings',
            'New Board meeting: '.$data['title'],
            $data['location'] ?? null,
            '/home?section=meetings',
        );

        return response()->json(['id' => $id], 201);
    }

    public function update(Request $request, int $meeting): JsonResponse
    {
        $this->useUtcSession();
        abort_unless(in_array($request->user('board')->role, ['admin', 'super_admin'], true), 403);
        $data = $request->validate([
            'title' => ['required', 'string', 'max:180'],
            'description' => ['nullable', 'string', 'max:5000'],
            'location' => ['nullable', 'string', 'max:255'],
            'starts_at' => ['required', 'date'],
            'ends_at' => ['required', 'date', 'after:starts_at'],
        ]);
        $data = $this->normalizeMeeting($data);
        DB::transaction(function () use ($request, $meeting, $data): void {
            $existing = DB::table('board_meetings')->where('id', $meeting)->lockForUpdate()->first();
            abort_unless($existing, 404);
            $changed = collect($data)->contains(function ($value, $key) use ($existing) {
                return $value !== $existing->{$key};
            });
            if (! $changed) return;
            DB::table('board_meetings')->where('id', $meeting)->update([...$data, 'updated_at' => now()]);
            $utcNow = now()->utc()->format('Y-m-d H:i:s');
            if ($existing->ends_at > $utcNow || $data['ends_at'] > $utcNow) {
                DB::table('board_members')->where('status', 'active')->where('id', '!=', $request->user('board')->id)
                    ->chunkById(200, function ($members) use ($data): void {
                        BoardNotifications::insertMany(
                            $members->pluck('id'),
                            'meetings',
                            'Meeting updated: '.$data['title'],
                            'Meeting details have changed. Please review your RSVP.',
                            '/home?section=meetings',
                        );
                    });
            }
        });
        return response()->json(['saved' => true]);
    }

    public function rsvp(Request $request, int $meeting): JsonResponse
    {
        $this->useUtcSession();
        $data = $request->validate(['response' => ['required', Rule::in(['going', 'maybe', 'declined'])]]);
        abort_unless(DB::table('board_meetings')->where('id', $meeting)->where('ends_at', '>', now()->utc())->exists(), 404);
        DB::table('board_meeting_rsvps')->updateOrInsert(
            ['meeting_id' => $meeting, 'member_id' => $request->user('board')->id],
            ['response' => $data['response'], 'created_at' => now(), 'updated_at' => now()]
        );

        return response()->json(['saved' => true]);
    }

    /**
     * One query for every meeting on the page. Counts include only active members.
     * Names are returned for people who are going. Maybe and declined stay counts only.
     *
     * @param  iterable<int, mixed>  $meetingIds
     * @return array<int, array{going: int, maybe: int, declined: int, going_names: array<int, string>}>
     */
    private function attendeeSummaries(iterable $meetingIds): array
    {
        $ids = collect($meetingIds)->map(fn ($id): int => (int) $id)->filter()->unique()->values();
        $summaries = [];
        foreach ($ids as $id) {
            $summaries[$id] = $this->emptyAttendeeSummary();
        }
        if ($ids->isEmpty()) {
            return $summaries;
        }

        $rows = DB::table('board_meeting_rsvps as r')
            ->join('board_members as bm', 'bm.id', '=', 'r.member_id')
            ->where('bm.status', 'active')
            ->whereIn('r.meeting_id', $ids->all())
            ->orderBy('bm.name')
            ->orderBy('bm.id')
            ->get(['r.meeting_id', 'r.response', 'bm.name']);

        foreach ($rows as $row) {
            $id = (int) $row->meeting_id;
            if (! isset($summaries[$id])) {
                continue;
            }
            if ($row->response === 'going') {
                $summaries[$id]['going']++;
                $summaries[$id]['going_names'][] = $row->name;
            } elseif ($row->response === 'maybe') {
                $summaries[$id]['maybe']++;
            } elseif ($row->response === 'declined') {
                $summaries[$id]['declined']++;
            }
        }

        return $summaries;
    }

    /**
     * @return array{going: int, maybe: int, declined: int, going_names: array<int, string>}
     */
    private function emptyAttendeeSummary(): array
    {
        return ['going' => 0, 'maybe' => 0, 'declined' => 0, 'going_names' => []];
    }

    private function normalizeMeeting(array $data): array
    {
        foreach (['description', 'location'] as $field) {
            if (array_key_exists($field, $data) && ($data[$field] === null || $data[$field] === '')) {
                $data[$field] = null;
            }
        }
        $data['starts_at'] = CarbonImmutable::parse($data['starts_at'])->utc()->format('Y-m-d H:i:s');
        $data['ends_at'] = CarbonImmutable::parse($data['ends_at'])->utc()->format('Y-m-d H:i:s');

        return $data;
    }

    private function useUtcSession(): void
    {
        if (DB::connection()->getDriverName() === 'mysql') {
            DB::statement("SET time_zone = '+00:00'");
        }
    }

    private function utcIso(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        return CarbonImmutable::parse((string) $value, 'UTC')->utc()->format('Y-m-d\TH:i:s\Z');
    }

    private function centralDisplay(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        return CarbonImmutable::parse((string) $value, 'UTC')->timezone('America/Chicago')->format('M j, Y, g:i A T');
    }

    private function centralInput(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        return CarbonImmutable::parse((string) $value, 'UTC')->timezone('America/Chicago')->format('Y-m-d\TH:i');
    }
}
