<?php

namespace Tests\Feature;

use App\Mail\BoardTestMail;
use App\Models\BoardMember;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class BoardCentralTimeAndMailTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    private function boardUrl(string $path): string
    {
        return 'https://theboard.clubhouseoncastell.com'.$path;
    }

    private function admin(string $email = 'central-admin@example.test'): BoardMember
    {
        $admin = BoardMember::create([
            'name' => 'Central Admin',
            'email' => $email,
            'password' => 'SecurePassword123!',
        ]);
        $admin->forceFill(['status' => 'active', 'role' => 'admin'])->save();

        return $admin;
    }

    public function test_dashboard_times_are_central_even_when_mysql_session_is_not_utc(): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-01 12:00:00', 'UTC'));
        $admin = $this->admin();
        DB::statement("SET time_zone = '+00:00'");
        $id = DB::table('board_meetings')->insertGetId([
            'title' => 'Evening social',
            'location' => 'New Braunfels',
            'starts_at' => '2026-12-16 23:00:00',
            'ends_at' => '2026-12-17 00:00:00',
            'created_by' => $admin->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::statement("SET time_zone = '-06:00'");

        $this->actingAs($admin, 'board')->getJson($this->boardUrl('/api/meetings'))
            ->assertOk()
            ->assertJsonPath('data.0.id', $id)
            ->assertJsonPath('data.0.timezone', 'America/Chicago')
            ->assertJsonPath('data.0.starts_at', '2026-12-16T23:00:00Z')
            ->assertJsonPath('data.0.ends_at', '2026-12-17T00:00:00Z')
            ->assertJsonPath('data.0.starts_at_local', '2026-12-16T17:00')
            ->assertJsonPath('data.0.ends_at_local', '2026-12-16T18:00')
            ->assertJsonPath('data.0.starts_at_display', 'Dec 16, 2026, 5:00 PM CST')
            ->assertJsonPath('data.0.ends_at_display', 'Dec 16, 2026, 6:00 PM CST');
    }

    public function test_creating_a_central_time_meeting_stores_utc_and_displays_central(): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-01 12:00:00', 'UTC'));
        $admin = $this->admin('create-central@example.test');

        $created = $this->actingAs($admin, 'board')->postJson($this->boardUrl('/api/meetings'), [
            'title' => 'Evening social',
            'starts_at' => '2026-12-16T17:00:00-06:00',
            'ends_at' => '2026-12-16T18:00:00-06:00',
        ])->assertCreated();

        DB::statement("SET time_zone = '+00:00'");
        $this->assertDatabaseHas('board_meetings', [
            'id' => $created->json('id'),
            'starts_at' => '2026-12-16 23:00:00',
            'ends_at' => '2026-12-17 00:00:00',
        ]);

        $this->actingAs($admin, 'board')->getJson($this->boardUrl('/api/meetings'))
            ->assertOk()
            ->assertJsonPath('data.0.starts_at', '2026-12-16T23:00:00Z')
            ->assertJsonPath('data.0.starts_at_display', 'Dec 16, 2026, 5:00 PM CST')
            ->assertJsonPath('data.0.starts_at_local', '2026-12-16T17:00');
    }

    public function test_mail_uses_resend_settings_and_test_command(): void
    {
        $this->assertSame('resend', config('mail.mailers.resend.transport'));
        $this->assertSame('array', config('mail.default'));
        $this->assertSame('no-reply@nbtx.club', config('mail.from.address'));
        $this->assertSame('The Board', config('mail.from.name'));

        Mail::fake();
        $this->artisan('board:test-email', ['email' => 'owner@example.test'])->assertSuccessful();
        Mail::assertSent(BoardTestMail::class, fn (BoardTestMail $mail): bool => $mail->hasTo('owner@example.test')
            && $mail->hasFrom('no-reply@nbtx.club', 'The Board'));
        $this->artisan('board:test-email', ['email' => 'not-an-email'])->assertFailed();
    }
}
