<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Catatan riwayat setiap pemesanan jasa (dibuat, status berubah, jadwal ulang, batal, dihapus).
 * Menyimpan salinan kode/nama supaya riwayat tetap ada walau pemesanannya sudah dihapus.
 */
class BookingLog extends Model
{
    public const ACTIONS = [
        'dibuat' => 'Pemesanan dibuat',
        'status' => 'Status diubah',
        'jadwal_ulang' => 'Jadwal diubah',
        'dibatalkan' => 'Dibatalkan',
        'dihapus' => 'Dihapus admin',
    ];

    protected $guarded = [];

    private static ?bool $ready = null;

    /** Buat tabel otomatis bila belum ada (hosting tanpa akses artisan/migrate). */
    public static function ensureTable(): bool
    {
        if (self::$ready !== null) {
            return self::$ready;
        }
        try {
            if (! Schema::hasTable('booking_logs')) {
                Schema::create('booking_logs', function (Blueprint $t) {
                    $t->id();
                    $t->unsignedBigInteger('booking_id')->nullable()->index();
                    $t->string('booking_code', 40)->index();
                    $t->string('service_name')->nullable();
                    $t->string('customer_name')->nullable();
                    $t->string('actor_type', 12)->default('system');   // customer | admin | system
                    $t->string('actor_name')->nullable();
                    $t->string('action', 20)->index();
                    $t->string('from_status', 40)->nullable();
                    $t->string('to_status', 40)->nullable();
                    $t->string('detail', 255)->nullable();
                    $t->timestamps();
                });
            }

            return self::$ready = true;
        } catch (\Throwable $e) {
            report($e);

            return self::$ready = false;
        }
    }

    /** Catat satu kejadian. Tidak pernah membuat proses utama gagal. Jangan dipanggil di dalam DB::transaction. */
    public static function record(Booking $b, string $action, string $actorType, ?string $actorName = null, ?string $from = null, ?string $to = null, ?string $detail = null): void
    {
        try {
            if (! self::ensureTable()) {
                return;
            }
            self::create([
                'booking_id' => $b->id, 'booking_code' => $b->code, 'service_name' => $b->service_name, 'customer_name' => $b->name,
                'actor_type' => $actorType, 'actor_name' => $actorName, 'action' => $action,
                'from_status' => $from, 'to_status' => $to, 'detail' => $detail ? mb_substr($detail, 0, 250) : null,
            ]);
        } catch (\Throwable $e) {
            report($e);
        }
    }

    public function booking()
    {
        return $this->belongsTo(Booking::class);
    }

    public function getActionLabelAttribute(): string
    {
        return self::ACTIONS[$this->action] ?? ucfirst($this->action);
    }

    public function getActorLabelAttribute(): string
    {
        return match ($this->actor_type) {
            'admin' => 'Admin' . ($this->actor_name ? ' (' . $this->actor_name . ')' : ''),
            'customer' => 'Pelanggan' . ($this->actor_name ? ' (' . $this->actor_name . ')' : ''),
            default => 'Sistem',
        };
    }
}
