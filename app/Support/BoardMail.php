<?php

namespace App\Support;

use Illuminate\Mail\Mailable;
use Illuminate\Support\Facades\Mail;
use RuntimeException;

class BoardMail
{
    public static function deliver(Mailable $mailable, string $to): void
    {
        $mailer = (string) config('mail.default');
        if (app()->environment('production') && in_array($mailer, ['log', 'array'], true)) {
            throw new RuntimeException('Refusing to send mail with the '.$mailer.' mailer in production. Set MAIL_MAILER=resend.');
        }

        $pending = Mail::to($to);
        if (config('queue.default') !== 'sync') {
            $pending->queue($mailable);

            return;
        }

        $pending->send($mailable);
    }
}
