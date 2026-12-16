<?php

return [
    'board' => ['domain' => env('BOARD_DOMAIN', 'nbtx.club')],
    'resend' => [
        'key' => env('RESEND_API_KEY'),
    ],
    'webpush' => [
        'public_key' => env('WEBPUSH_VAPID_PUBLIC_KEY'),
        'private_key' => env('WEBPUSH_VAPID_PRIVATE_KEY'),
        'subject' => env('WEBPUSH_VAPID_SUBJECT', 'mailto:contact@clubhouseoncastell.com'),
    ],
];
