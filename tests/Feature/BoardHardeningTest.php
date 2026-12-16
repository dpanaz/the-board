<?php

namespace Tests\Feature;

use App\Models\BoardMember;
use App\Services\BoardWebPush;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Mail\Transport\ArrayTransport;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class BoardHardeningTest extends TestCase
{
    use RefreshDatabase;

    private function boardUrl(string $path): string
    {
        return 'https://theboard.clubhouseoncastell.com'.$path;
    }

    private function member(string $email, string $name = 'Member', array $extra = []): BoardMember
    {
        $member = BoardMember::create([
            'name' => $name,
            'email' => $email,
            'password' => 'SecurePassword123!',
        ]);
        $member->forceFill(array_merge(['status' => 'active', 'role' => 'member'], $extra))->save();

        return $member->fresh();
    }

    private function invitationToken(string $url): string
    {
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

        return (string) ($query['token'] ?? '');
    }

    public function test_signed_in_members_are_sent_home_and_guests_still_see_the_welcome_page(): void
    {
        $this->get($this->boardUrl('/'))
            ->assertOk()
            ->assertSee('MEMBER LOGIN')
            ->assertHeader('X-Frame-Options', 'DENY')
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('Referrer-Policy', 'strict-origin-when-cross-origin');

        $member = $this->member('home-redirect@example.test');
        $this->actingAs($member, 'board')
            ->get($this->boardUrl('/login'))
            ->assertRedirect(route('board.home'));

        $this->get($this->boardUrl('/?section=meetings'))
            ->assertRedirect(route('board.home', ['section' => 'meetings']));
    }

    public function test_password_reset_page_keeps_its_stricter_referrer_policy(): void
    {
        $this->get($this->boardUrl('/reset-password/sample-token?email=owner@example.test'))
            ->assertOk()
            ->assertHeader('Referrer-Policy', 'no-referrer')
            ->assertHeader('X-Frame-Options', 'DENY');
    }

    public function test_changing_the_password_ends_the_existing_session(): void
    {
        $member = $this->member('session-reset@example.test');

        $this->post($this->boardUrl('/login'), [
            'email' => $member->email,
            'password' => 'SecurePassword123!',
        ])->assertRedirect(route('board.home'));

        $this->get($this->boardUrl('/home'))->assertOk();

        $member->forceFill(['password' => 'RotatedPassword123!'])->save();
        auth('board')->forgetUser();

        $this->get($this->boardUrl('/home'))->assertRedirect(route('board.login'));
        $this->assertGuest('board');
    }

    public function test_login_is_rate_limited_per_account(): void
    {
        $member = $this->member('throttle-login@example.test');

        for ($attempt = 0; $attempt < 5; $attempt++) {
            $this->post($this->boardUrl('/login'), [
                'email' => $member->email,
                'password' => 'wrong-password-value',
            ])->assertSessionHasErrors('email');
        }

        $this->post($this->boardUrl('/login'), [
            'email' => $member->email,
            'password' => 'wrong-password-value',
        ])->assertStatus(429);
    }

    public function test_chat_messages_do_not_consume_the_discussion_rate_limit(): void
    {
        $first = $this->member('limit-first@example.test');
        $second = $this->member('limit-second@example.test');
        $conversation = $this->actingAs($first, 'board')->postJson($this->boardUrl('/api/conversations'), [
            'type' => 'direct',
            'member_ids' => [$second->id],
        ])->assertCreated()->json('id');

        for ($i = 0; $i < 5; $i++) {
            $this->postJson($this->boardUrl('/api/conversations/'.$conversation.'/messages'), [
                'body' => 'Hello '.$i,
            ])->assertCreated();
        }

        $this->postJson($this->boardUrl('/api/discussions'), [
            'title' => 'Should we expand hours?',
            'category' => 'What Do You Think?',
            'body' => 'Looking for advice from other owners.',
        ])->assertCreated();
    }

    public function test_profile_updates_cannot_change_role_status_email_or_password(): void
    {
        $member = $this->member('profile-guard@example.test', 'Original Name');

        $this->actingAs($member, 'board')->patchJson($this->boardUrl('/api/profile'), [
            'name' => 'Updated Name',
            'role' => 'super_admin',
            'status' => 'suspended',
            'email' => 'evil@example.test',
            'password' => 'StolenPassword123!',
        ])->assertOk();

        $fresh = $member->fresh();
        $this->assertSame('Updated Name', $fresh->name);
        $this->assertSame('member', $fresh->role);
        $this->assertSame('active', $fresh->status);
        $this->assertSame('profile-guard@example.test', $fresh->email);
        $this->assertTrue(Hash::check('SecurePassword123!', $fresh->password));
    }

    public function test_replies_and_votes_are_hidden_when_the_author_is_no_longer_active(): void
    {
        $author = $this->member('author@example.test');
        $reader = $this->member('reader@example.test');
        $id = $this->actingAs($author, 'board')->postJson($this->boardUrl('/api/discussions'), [
            'title' => 'Should I hire a bookkeeper?',
            'category' => "Should I or Shouldn't I?",
            'body' => 'I am weighing the cost against the time I spend on the books.',
        ])->assertCreated()->json('id');

        $this->actingAs($reader, 'board')->postJson($this->boardUrl('/api/discussions/'.$id.'/replies'), [
            'body' => 'Yes, do it.',
        ])->assertCreated();

        $author->forceFill(['status' => 'suspended'])->save();

        $this->actingAs($reader, 'board')->postJson($this->boardUrl('/api/discussions/'.$id.'/replies'), [
            'body' => 'Another thought.',
        ])->assertNotFound();
        $this->postJson($this->boardUrl('/api/discussions/'.$id.'/vote'), [
            'choice' => 'do_it',
        ])->assertNotFound();
        $this->getJson($this->boardUrl('/api/discussions/'.$id))->assertNotFound();
    }

    public function test_another_member_cannot_write_a_discussion_outcome(): void
    {
        $author = $this->member('outcome-author@example.test');
        $other = $this->member('outcome-other@example.test');
        $id = $this->actingAs($author, 'board')->postJson($this->boardUrl('/api/discussions'), [
            'title' => 'What worked for your launch?',
            'category' => 'Lessons Learned',
            'body' => 'I want to hear what other owners would repeat.',
        ])->assertCreated()->json('id');

        $this->actingAs($other, 'board')->postJson($this->boardUrl('/api/discussions/'.$id.'/outcome'), [
            'outcome' => 'I decided to wait until next year.',
        ])->assertNotFound();

        $this->actingAs($author, 'board')->postJson($this->boardUrl('/api/discussions/'.$id.'/outcome'), [
            'outcome' => 'I decided to wait until next year.',
        ])->assertOk();
    }

    public function test_long_meeting_titles_fit_in_notifications_and_link_to_the_dashboard(): void
    {
        $admin = $this->member('meeting-admin@example.test', 'Admin', ['role' => 'admin']);
        $member = $this->member('meeting-member@example.test');
        $title = str_repeat('A', 180);

        $this->actingAs($admin, 'board')->postJson($this->boardUrl('/api/meetings'), [
            'title' => $title,
            'starts_at' => now()->addDays(2)->toIso8601String(),
            'ends_at' => now()->addDays(2)->addHour()->toIso8601String(),
        ])->assertCreated();

        $notification = DB::table('board_notifications')->where('member_id', $member->id)->first();
        $this->assertNotNull($notification);
        $this->assertLessThanOrEqual(180, mb_strlen($notification->title));
        $this->assertSame('/home?section=meetings', $notification->url);
        $this->assertStringStartsWith('New Board meeting:', $notification->title);
    }

    public function test_saving_an_unchanged_meeting_does_not_notify_members_again(): void
    {
        $admin = $this->member('quiet-admin@example.test', 'Admin', ['role' => 'admin']);
        $member = $this->member('quiet-member@example.test');
        $start = now()->addDays(4)->startOfMinute();
        $fields = [
            'title' => 'Quiet breakfast',
            'location' => 'The Clubhouse',
            'description' => '',
            'starts_at' => $start->toIso8601String(),
            'ends_at' => $start->copy()->addHour()->toIso8601String(),
        ];

        $id = $this->actingAs($admin, 'board')->postJson($this->boardUrl('/api/meetings'), $fields)
            ->assertCreated()->json('id');
        $this->patchJson($this->boardUrl('/api/meetings/'.$id), $fields)->assertOk();

        $this->assertSame(1, DB::table('board_notifications')->where('member_id', $member->id)->count());
        $this->assertDatabaseMissing('board_notifications', [
            'member_id' => $member->id,
            'title' => 'Meeting updated: Quiet breakfast',
        ]);
    }

    public function test_a_missed_scheduler_minute_still_sends_the_day_before_reminder(): void
    {
        $admin = $this->member('window-admin@example.test', 'Admin', ['role' => 'admin']);
        $attendee = $this->member('window-attendee@example.test');
        $meeting = DB::table('board_meetings')->insertGetId([
            'title' => 'Late window',
            'starts_at' => now()->utc()->addMinutes(1440 - 8),
            'ends_at' => now()->utc()->addMinutes(1440 - 8)->addHour(),
            'created_by' => $admin->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('board_meeting_rsvps')->insert([
            'meeting_id' => $meeting,
            'member_id' => $attendee->id,
            'response' => 'going',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->artisan('board:meeting-reminders')->assertSuccessful();
        $this->artisan('board:meeting-reminders')->assertSuccessful();

        $this->assertDatabaseCount('board_meeting_reminders', 1);
        $this->assertDatabaseHas('board_notifications', [
            'member_id' => $attendee->id,
            'title' => 'Meeting tomorrow: Late window',
            'url' => '/home?section=meetings',
        ]);
    }

    public function test_reinviting_replaces_the_previous_link_and_mail_comes_from_the_club_address(): void
    {
        $admin = $this->member('invite-admin@example.test', 'Admin', ['role' => 'admin']);
        $first = $this->actingAs($admin, 'board')->postJson($this->boardUrl('/api/admin/invitations'), [
            'email' => ' New.Owner@Example.TEST ',
        ])->assertCreated();
        $second = $this->postJson($this->boardUrl('/api/admin/invitations'), [
            'email' => 'new.owner@example.test',
        ])->assertCreated();

        $oldToken = $this->invitationToken($first->json('invitation_url'));
        $newToken = $this->invitationToken($second->json('invitation_url'));
        $this->assertNotSame($oldToken, $newToken);

        $transport = Mail::mailer()->getSymfonyTransport();
        $this->assertInstanceOf(ArrayTransport::class, $transport);
        $email = $transport->messages()->last()->getOriginalMessage();
        $this->assertSame('no-reply@nbtx.club', $email->getFrom()[0]->getAddress());
        $this->assertStringContainsString($newToken, $email->getTextBody());

        $this->actingAsGuest('board');
        $this->post($this->boardUrl('/join'), [
            'token' => $oldToken,
            'name' => 'Old Link',
            'password' => 'SecurePassword123!',
            'password_confirmation' => 'SecurePassword123!',
        ])->assertSessionHasErrors('token');
        $this->post($this->boardUrl('/join'), [
            'token' => $newToken,
            'name' => 'New Owner',
            'password' => 'SecurePassword123!',
            'password_confirmation' => 'SecurePassword123!',
        ])->assertRedirect(route('board.login'));
        $this->assertDatabaseHas('board_members', [
            'email' => 'new.owner@example.test',
            'status' => 'pending',
        ]);
    }

    public function test_accepting_an_invitation_for_an_existing_account_does_not_error(): void
    {
        $this->member('already@example.test');
        DB::table('board_invitations')->insert([
            'email' => 'already@example.test',
            'token_hash' => hash('sha256', 'existing-account-token'),
            'expires_at' => now()->addDay(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->post($this->boardUrl('/join'), [
            'token' => 'existing-account-token',
            'name' => 'Duplicate',
            'password' => 'SecurePassword123!',
            'password_confirmation' => 'SecurePassword123!',
        ])->assertSessionHasErrors('token');

        $this->assertSame(1, BoardMember::where('email', 'already@example.test')->count());
    }

    public function test_join_rejects_passwords_longer_than_the_hash_limit(): void
    {
        DB::table('board_invitations')->insert([
            'email' => 'long-password@example.test',
            'token_hash' => hash('sha256', 'long-password-token'),
            'expires_at' => now()->addDay(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->post($this->boardUrl('/join'), [
            'token' => 'long-password-token',
            'name' => 'Long Password',
            'password' => str_repeat('a', 73),
            'password_confirmation' => str_repeat('a', 73),
        ])->assertSessionHasErrors('password');
        $this->assertDatabaseCount('board_members', 0);
    }

    public function test_push_subscriptions_reject_private_and_credentialed_endpoints(): void
    {
        $member = $this->member('push-guard@example.test');

        foreach ([
            'https://127.0.0.1/push',
            'https://10.0.0.5/push',
            'https://user:secret@push.example.test/device',
        ] as $endpoint) {
            $this->actingAs($member, 'board')->postJson($this->boardUrl('/api/push/subscribe'), [
                'endpoint' => $endpoint,
                'keys' => ['p256dh' => 'device-key', 'auth' => 'device-auth'],
            ])->assertStatus(422);
        }

        $this->assertDatabaseCount('board_push_subscriptions', 0);
    }

    public function test_push_delivery_skips_private_network_endpoints(): void
    {
        config()->set('services.webpush.public_key', 'test-public-key');
        config()->set('services.webpush.private_key', 'test-private-key');
        $member = $this->member('push-skip@example.test');
        DB::table('board_push_subscriptions')->insert([
            'member_id' => $member->id,
            'endpoint' => 'https://127.0.0.1/push',
            'endpoint_hash' => hash('sha256', 'https://127.0.0.1/push'),
            'p256dh' => 'device-key',
            'auth' => 'device-auth',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        (new BoardWebPush())->deliver($member->id, 'messages', 'Hello', 'Body', '/home');

        $this->assertDatabaseHas('board_push_subscriptions', ['member_id' => $member->id]);
    }

    public function test_long_member_names_fit_in_message_notifications(): void
    {
        $sender = $this->member('message-sender@example.test', str_repeat('N', 200));
        $recipient = $this->member('message-recipient@example.test');
        $conversation = $this->actingAs($sender, 'board')->postJson($this->boardUrl('/api/conversations'), [
            'type' => 'direct',
            'member_ids' => [$recipient->id],
        ])->assertCreated()->json('id');

        $this->postJson($this->boardUrl('/api/conversations/'.$conversation.'/messages'), [
            'body' => 'Hello',
        ])->assertCreated();

        $notification = DB::table('board_notifications')->where('member_id', $recipient->id)->first();
        $this->assertNotNull($notification);
        $this->assertLessThanOrEqual(180, mb_strlen($notification->title));
        $this->assertStringStartsWith('New message from ', $notification->title);
    }

    public function test_long_member_names_fit_in_referral_notifications(): void
    {
        $sender = $this->member('referral-sender@example.test', str_repeat('N', 200));
        $recipient = $this->member('referral-recipient@example.test');

        $this->actingAs($sender, 'board')->postJson($this->boardUrl('/api/referrals'), [
            'to_member_id' => $recipient->id,
            'subject' => 'Introduction',
        ])->assertCreated();

        $notification = DB::table('board_notifications')->where('member_id', $recipient->id)->first();
        $this->assertNotNull($notification);
        $this->assertLessThanOrEqual(180, mb_strlen($notification->title));
        $this->assertSame('/home?section=referrals', $notification->url);
    }

    public function test_installed_app_opens_the_member_home_and_uses_the_club_icon(): void
    {
        $manifest = json_decode(file_get_contents(public_path('manifest.webmanifest')), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('/home', $manifest['start_url']);
        $worker = file_get_contents(public_path('board-sw.js'));
        $this->assertStringContainsString("icon: '/board-icon.svg?v=2'", $worker);
        $this->assertStringNotContainsString('favicon.ico', $worker);
    }
}
