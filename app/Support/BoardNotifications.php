<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;

class BoardNotifications
{
    public const TITLE_LIMIT = 180;

    public const BODY_LIMIT = 300;

    public static function clip(?string $value, int $limit): ?string
    {
        if ($value === null) {
            return null;
        }

        return mb_strimwidth($value, 0, $limit, '…');
    }

    /**
     * @param  iterable<int, int|string>  $memberIds
     */
    public static function insertMany(iterable $memberIds, string $category, string $title, ?string $body, string $url): void
    {
        $now = now();
        $rows = [];
        foreach ($memberIds as $memberId) {
            $rows[] = [
                'member_id' => $memberId,
                'category' => $category,
                'title' => self::clip($title, self::TITLE_LIMIT),
                'body' => self::clip($body, self::BODY_LIMIT),
                'url' => $url,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        foreach (array_chunk($rows, 200) as $chunk) {
            DB::table('board_notifications')->insert($chunk);
        }
    }
}
