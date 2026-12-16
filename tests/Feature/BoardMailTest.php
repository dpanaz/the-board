<?php

namespace Tests\Feature;

use App\Mail\BoardInvitationMail;
use App\Mail\BoardTestMail;
use App\Models\BoardMember;
use App\Support\BoardMail;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use RuntimeException;
use Tests\TestCase;

class BoardMailTest extends TestCase
{
    use RefreshDatabase;

    private function boardUrl(string $path): string
    {
        return 'https://nbtx.club'.$path;
    }

    private function admin(): BoardMember
    {
        $admin = BoardMember::create([
            'name' => 'Mail Admin',
            'email' => 'mail-admin@example.test',
            'password' => 'SecurePassword123!',
        ]);
        $admin->forceFill(['status' => 'active', 'role' => 'admin'])->save();

        return $admin;
    }

    public function test_mail_is_addressed_from_nbtx_club_using_the_app_name(): void
    {
        $this->assertSame('resend', config('mail.mailers.resend.transport'));
        $this->assertSame('array', config('mail.default'));
        $this->assertSame('no-reply@nbtx.club', config('mail.from.address'));
        $this->assertSame(config('app.name'), config('mail.from.name'));
        $this->assertSame('The Board', config('mail.from.name'));

        Mail::fake();
        $this->actingAs($this->admin(), 'board')->postJson($this->boardUrl('/api/admin/invitations'), [
            'email' => 'guest@example.test',
        ])->assertCreated()->assertJsonPath('email_sent', true);

        Mail::assertSent(BoardInvitationMail::class, function (BoardInvitationMail $mail): bool {
            return $mail->hasTo('guest@example.test')
                && $mail->hasFrom('no-reply@nbtx.club', 'The Board')
                && str_contains($mail->inviteUrl, 'https://nbtx.club/join');
        });
    }

    public function test_test_email_command_uses_the_configured_mailer(): void
    {
        Mail::fake();
        $this->artisan('board:test-email', ['email' => 'owner@example.test'])->assertSuccessful();
        Mail::assertSent(BoardTestMail::class, fn (BoardTestMail $mail): bool => $mail->hasTo('owner@example.test')
            && $mail->hasFrom('no-reply@nbtx.club', config('mail.from.name')));

        $this->artisan('board:test-email', ['email' => 'not-an-email'])->assertFailed();
    }

    public function test_mail_is_queued_when_a_queue_connection_is_configured(): void
    {
        config(['queue.default' => 'database']);
        Mail::fake();

        $this->actingAs($this->admin(), 'board')->postJson($this->boardUrl('/api/admin/invitations'), [
            'email' => 'queued@example.test',
        ])->assertCreated()->assertJsonPath('email_sent', true);

        Mail::assertQueued(BoardInvitationMail::class, fn (BoardInvitationMail $mail): bool => $mail->hasTo('queued@example.test'));
        Mail::assertNothingSent();
    }

    public function test_production_refuses_the_log_mailer(): void
    {
        config(['mail.default' => 'log']);
        $this->app['env'] = 'production';
        Mail::fake();

        $this->expectException(RuntimeException::class);
        BoardMail::deliver(new BoardTestMail(), 'guest@example.test');
    }
}
