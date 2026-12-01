<?php

namespace App\Support;

use App\Models\UserNotification;

class Notify
{
    public static function to(?int $userId, string $type, string $title, ?string $body = null, ?string $url = null): void
    {
        if (! $userId) {
            return;
        }
        UserNotification::create(['user_id' => $userId, 'type' => $type, 'title' => $title, 'body' => $body, 'url' => $url]);
    }

    /** Kirim satu notifikasi yang sama ke banyak pengguna sekaligus (insert massal, per 500 baris). */
    public static function toMany(iterable $userIds, string $type, string $title, ?string $body = null, ?string $url = null): void
    {
        $now = now();
        $rows = [];
        foreach ($userIds as $id) {
            $rows[] = ['user_id' => $id, 'type' => $type, 'title' => $title, 'body' => $body, 'url' => $url, 'created_at' => $now, 'updated_at' => $now];
            if (count($rows) >= 500) {
                UserNotification::insert($rows);
                $rows = [];
            }
        }
        if ($rows) {
            UserNotification::insert($rows);
        }
    }
}
