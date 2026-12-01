<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Tabel ini juga dibuat otomatis oleh aplikasi bila belum ada, jadi aman dijalankan di mana pun.
        if (Schema::hasTable('booking_logs')) {
            return;
        }
        Schema::create('booking_logs', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('booking_id')->nullable()->index();
            $t->string('booking_code', 40)->index();
            $t->string('service_name')->nullable();
            $t->string('customer_name')->nullable();
            $t->string('actor_type', 12)->default('system');
            $t->string('actor_name')->nullable();
            $t->string('action', 20)->index();
            $t->string('from_status', 40)->nullable();
            $t->string('to_status', 40)->nullable();
            $t->string('detail', 255)->nullable();
            $t->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('booking_logs');
    }
};
