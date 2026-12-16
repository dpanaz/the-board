<?php

namespace App\Support;

use Carbon\Carbon;
use Carbon\CarbonInterface;
use InvalidArgumentException;

/**
 * Meeting times are entered as America/Chicago wall times and stored as UTC.
 * Strings that already include an offset are absolute instants.
 */
class CentralTime
{
    public const ZONE = 'America/Chicago';

    public static function parse(string $value): Carbon
    {
        $value = trim($value);
        if (! preg_match('/^\d{4}-\d{2}-\d{2}[T ]\d{2}:\d{2}(:\d{2})?(\.\d+)?(Z|[+-]\d{2}:?\d{2})?$/', $value)) {
            throw new InvalidArgumentException('Invalid meeting time.');
        }

        if (preg_match('/(?:Z|[+-]\d{2}:?\d{2})$/i', $value)) {
            return Carbon::parse($value)->utc();
        }

        return Carbon::parse($value, self::ZONE)->utc();
    }

    public static function store(CarbonInterface $instant): string
    {
        return Carbon::parse($instant)->utc()->format('Y-m-d H:i:s');
    }

    public static function instant(?string $stored): ?Carbon
    {
        if ($stored === null || $stored === '') {
            return null;
        }

        return Carbon::parse($stored, 'UTC');
    }

    public static function display(?string $stored): ?string
    {
        return self::instant($stored)?->timezone(self::ZONE)->format('M j, Y, g:i A T');
    }

    public static function localInput(?string $stored): ?string
    {
        return self::instant($stored)?->timezone(self::ZONE)->format('Y-m-d\TH:i');
    }

    public static function iso(?string $stored): ?string
    {
        return self::instant($stored)?->utc()->format('Y-m-d\TH:i:s\Z');
    }
}
