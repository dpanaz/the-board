<?php

namespace App\Console\Commands;

use App\Mail\BoardTestMail;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Mail;

class SendBoardTestEmail extends Command
{
    protected $signature = 'board:test-email {email : Address that should receive the test}';

    protected $description = 'Send a test message through the configured mailer';

    public function handle(): int
    {
        $email = strtolower(trim((string) $this->argument('email')));
        if (! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $this->error('A valid email is required.');

            return self::FAILURE;
        }

        Mail::to($email)->send(new BoardTestMail());
        $this->info('Test email sent to '.$email.' via '.config('mail.default').'.');

        return self::SUCCESS;
    }
}
