<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Booking extends Model
{
    public const STATUSES = ['Menunggu Konfirmasi', 'Dikonfirmasi', 'Selesai', 'Dibatalkan'];

    /** Status yang masih bisa dijadwal ulang / dibatalkan pelanggan. */
    public const ACTIVE = ['Menunggu Konfirmasi', 'Dikonfirmasi'];

    protected $guarded = [];
    protected $casts = [
        'date' => 'date', 'previous_date' => 'date',
        'rescheduled_at' => 'datetime', 'cancelled_at' => 'datetime',
    ];

    /** Jam mulai slot ("08.00–10.00" -> [8, 0]). */
    public static function slotStart(string $time): array
    {
        return preg_match('/^(\d{1,2})[.:](\d{2})/u', $time, $m) ? [(int) $m[1], (int) $m[2]] : [0, 0];
    }

    /** Waktu mulai kunjungan untuk tanggal + slot tertentu, dalam zona waktu lokasi layanan. */
    public static function startsAtFor(string $date, string $time): \Illuminate\Support\Carbon
    {
        [$h, $m] = self::slotStart($time);

        return \Illuminate\Support\Carbon::parse(substr($date, 0, 10), config('clover.booking.timezone'))->setTime($h, $m);
    }

    public function startsAt(): \Illuminate\Support\Carbon
    {
        return self::startsAtFor($this->date->toDateString(), (string) $this->time);
    }

    public function isActive(): bool
    {
        return in_array($this->status, self::ACTIVE, true);
    }

    /** Tanggal booking ini sedang diblokir admin (libur). */
    public function dateIsBlocked(): bool
    {
        return BlockedDate::reasonFor($this->service_id, $this->date->toDateString()) !== null;
    }

    /**
     * Boleh diubah (jadwal ulang / batal) bila masih aktif dan minimal N jam sebelum kunjungan.
     * Bila tanggalnya diblokir admin, pelanggan selalu boleh menjadwal ulang atau membatalkan.
     */
    public function canChange(): bool
    {
        if (! $this->isActive()) {
            return false;
        }
        if ($this->dateIsBlocked()) {
            return true;
        }

        return now()->addHours((int) config('clover.booking.change_min_hours', 24))->lte($this->startsAt());
    }

    public function canReschedule(): bool
    {
        return $this->canChange() && (int) $this->reschedule_count < (int) config('clover.booking.max_reschedules', 2);
    }

    public function getRouteKeyName(): string
    {
        return 'code';
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    /** Riwayat untuk pelanggan: sama dengan timeline(), tetapi pelaku ditulis "Anda" / "Tim Clover". */
    public function customerTimeline(): array
    {
        return array_map(function (array $e) {
            $e['who'] = str_starts_with($e['who'], 'Pelanggan') ? 'Anda' : (str_starts_with($e['who'], 'Admin') ? 'Tim Clover' : 'Sistem');

            return $e;
        }, $this->timeline());
    }

    public function logs()
    {
        return $this->hasMany(BookingLog::class)->orderBy('created_at')->orderBy('id');
    }

    /** Catatan log milik pemesanan ini; kosong (bukan error) bila tabel log belum ada / tidak bisa dibuat. */
    private function safeLogs()
    {
        try {
            if ($this->relationLoaded('logs')) {
                return $this->logs;
            }

            return BookingLog::ensureTable() ? $this->logs()->get() : collect();
        } catch (\Throwable $e) {
            report($e);

            return collect();
        }
    }

    /**
     * Garis waktu riwayat untuk admin. Memakai catatan log bila ada; pemesanan lama yang belum punya log
     * dilengkapi dari kolom yang sudah tersimpan (dibuat, jadwal ulang, batal).
     *
     * @return array<int, array{at:\Illuminate\Support\Carbon, title:string, detail:?string, who:string}>
     */
    public function timeline(): array
    {
        $rows = [];
        $logs = $this->safeLogs();
        foreach ($logs as $l) {
            $detail = $l->detail;
            if ($l->action === 'status' && $l->from_status && $l->to_status) {
                $detail = $l->from_status . ' → ' . $l->to_status . ($detail ? ' · ' . $detail : '');
            }
            $rows[] = ['at' => $l->created_at, 'title' => $l->action_label, 'detail' => $detail, 'who' => $l->actor_label];
        }

        if (! $logs->contains('action', 'dibuat')) {
            $rows[] = ['at' => $this->created_at, 'title' => 'Pemesanan dibuat', 'detail' => $this->service_name . ' · ' . $this->date->format('d-m-Y') . ' ' . $this->time, 'who' => 'Pelanggan (' . $this->name . ')'];
        }
        if ($logs->isEmpty()) {
            if ($this->rescheduled_at) {
                $rows[] = ['at' => $this->rescheduled_at, 'title' => 'Jadwal diubah', 'detail' => 'Dari ' . $this->previous_date?->format('d-m-Y') . ' ' . $this->previous_time . ' (total ' . (int) $this->reschedule_count . 'x)', 'who' => 'Pelanggan'];
            }
            if ($this->cancelled_at) {
                $rows[] = ['at' => $this->cancelled_at, 'title' => 'Dibatalkan', 'detail' => $this->cancel_reason, 'who' => $this->cancel_reason === 'Dibatalkan oleh admin' ? 'Admin' : 'Pelanggan'];
            } elseif (in_array($this->status, ['Dikonfirmasi', 'Selesai'], true) && $this->updated_at->gt($this->created_at)) {
                $rows[] = ['at' => $this->updated_at, 'title' => 'Status diubah', 'detail' => 'Menjadi ' . $this->status, 'who' => 'Admin'];
            }
        }
        usort($rows, fn ($a, $b) => $a['at'] <=> $b['at']);

        return $rows;
    }

    public function service()
    {
        return $this->belongsTo(Service::class);
    }

    public function canView(?User $user): bool
    {
        if (! $this->user_id) {
            return true;
        }

        return $user && ((int) $user->id === (int) $this->user_id || $user->isAdmin());
    }
}
