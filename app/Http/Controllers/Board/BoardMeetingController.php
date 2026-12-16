<?php

namespace App\Http\Controllers\Board;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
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
            ->selectSub(function ($query): void {
                $query->from('board_meeting_rsvps')->selectRaw('count(*)')
                    ->whereColumn('meeting_id', 'm.id')->where('response', 'going');
            }, 'attending_count')
            ->orderBy('m.starts_at')
            ->paginate(30);

        $meetings->through(function (object $meeting): object {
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
        $data['starts_at'] = CarbonImmutable::parse($data['starts_at'])->utc()->format('Y-m-d H:i:s');
        $data['ends_at'] = CarbonImmutable::parse($data['ends_at'])->utc()->format('Y-m-d H:i:s');

        $id = DB::table('board_meetings')->insertGetId([
            ...$data,
            'created_by' => $request->user('board')->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $members = DB::table('board_members')->where('status', 'active')
            ->where('id', '!=', $request->user('board')->id)->pluck('id');
        foreach ($members as $memberId) {
            DB::table('board_notifications')->insert([
                'member_id' => $memberId, 'category' => 'meetings',
                'title' => 'New Board meeting: '.$data['title'],
                'body' => $data['location'] ?? null, 'url' => '/?section=meetings',
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }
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
        $data['starts_at'] = CarbonImmutable::parse($data['starts_at'])->utc()->format('Y-m-d H:i:s');
        $data['ends_at'] = CarbonImmutable::parse($data['ends_at'])->utc()->format('Y-m-d H:i:s');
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
                        DB::table('board_notifications')->insert($members->map(fn ($member) => [
                            'member_id' => $member->id, 'category' => 'meetings',
                            'title' => 'Meeting updated: '.$data['title'],
                            'body' => 'Meeting details have changed. Please review your RSVP.',
                            'url' => '/home?section=meetings', 'created_at' => now(), 'updated_at' => now(),
                        ])->all());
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
