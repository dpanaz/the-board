<?php

namespace App\Http\Controllers\Board;

use App\Http\Controllers\Controller;
use App\Support\CentralTime;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class BoardMeetingController extends Controller
{
    public function index(Request $request): JsonResponse
    {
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

        return response()->json($meetings->through(fn (object $meeting): array => $this->present($meeting)));
    }

    public function store(Request $request): JsonResponse
    {
        abort_unless($this->canManage($request), 403);
        [$data, $starts, $ends] = $this->schedule($request);
        $id = DB::table('board_meetings')->insertGetId([
            'title' => $data['title'],
            'description' => $data['description'] ?? null,
            'location' => $data['location'] ?? null,
            'starts_at' => CentralTime::store($starts),
            'ends_at' => CentralTime::store($ends),
            'created_by' => $request->user('board')->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $when = CentralTime::display(CentralTime::store($starts));
        $members = DB::table('board_members')->where('status', 'active')
            ->where('id', '!=', $request->user('board')->id)->pluck('id');
        foreach ($members as $memberId) {
            DB::table('board_notifications')->insert([
                'member_id' => $memberId, 'category' => 'meetings',
                'title' => 'New Board meeting: '.$data['title'],
                'body' => trim($when.(($data['location'] ?? '') !== '' ? ' · '.$data['location'] : '')),
                'url' => '/?section=meetings',
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        return response()->json(['id' => $id], 201);
    }

    public function update(Request $request, int $meeting): JsonResponse
    {
        abort_unless($this->canManage($request), 403);
        abort_unless(DB::table('board_meetings')->where('id', $meeting)->exists(), 404);
        [$data, $starts, $ends] = $this->schedule($request);
        DB::table('board_meetings')->where('id', $meeting)->update([
            'title' => $data['title'],
            'description' => $data['description'] ?? null,
            'location' => $data['location'] ?? null,
            'starts_at' => CentralTime::store($starts),
            'ends_at' => CentralTime::store($ends),
            'updated_at' => now(),
        ]);

        $row = DB::table('board_meetings')->where('id', $meeting)->first();

        return response()->json($this->present($row));
    }

    public function rsvp(Request $request, int $meeting): JsonResponse
    {
        $data = $request->validate(['response' => ['required', Rule::in(['going', 'maybe', 'declined'])]]);
        abort_unless(DB::table('board_meetings')->where('id', $meeting)->where('ends_at', '>', now()->utc())->exists(), 404);
        DB::table('board_meeting_rsvps')->updateOrInsert(
            ['meeting_id' => $meeting, 'member_id' => $request->user('board')->id],
            ['response' => $data['response'], 'created_at' => now(), 'updated_at' => now()]
        );

        return response()->json(['saved' => true]);
    }

    private function canManage(Request $request): bool
    {
        return in_array($request->user('board')->role, ['admin', 'super_admin'], true);
    }

    /**
     * @return array{0: array<string, mixed>, 1: \Carbon\Carbon, 2: \Carbon\Carbon}
     */
    private function schedule(Request $request): array
    {
        $data = $request->validate([
            'title' => ['required', 'string', 'max:180'],
            'description' => ['nullable', 'string', 'max:5000'],
            'location' => ['nullable', 'string', 'max:255'],
            'starts_at' => ['required', 'string', 'max:40'],
            'ends_at' => ['required', 'string', 'max:40'],
        ]);

        try {
            $starts = CentralTime::parse($data['starts_at']);
            $ends = CentralTime::parse($data['ends_at']);
        } catch (\InvalidArgumentException) {
            throw ValidationException::withMessages([
                'starts_at' => 'Enter a valid start and end time.',
            ]);
        }

        if ($starts->lessThanOrEqualTo(now())) {
            throw ValidationException::withMessages([
                'starts_at' => 'The start time must be in the future.',
            ]);
        }
        if ($ends->lessThanOrEqualTo($starts)) {
            throw ValidationException::withMessages([
                'ends_at' => 'The end time must be after the start time.',
            ]);
        }

        return [$data, $starts, $ends];
    }

    private function present(object $meeting): array
    {
        return [
            'id' => $meeting->id,
            'title' => $meeting->title,
            'description' => $meeting->description,
            'location' => $meeting->location,
            'starts_at' => CentralTime::iso($meeting->starts_at),
            'ends_at' => CentralTime::iso($meeting->ends_at),
            'starts_at_local' => CentralTime::localInput($meeting->starts_at),
            'ends_at_local' => CentralTime::localInput($meeting->ends_at),
            'starts_at_display' => CentralTime::display($meeting->starts_at),
            'ends_at_display' => CentralTime::display($meeting->ends_at),
            'timezone' => CentralTime::ZONE,
            'my_rsvp' => $meeting->my_rsvp ?? null,
            'attending_count' => (int) ($meeting->attending_count ?? 0),
        ];
    }
}
