<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Remembers that a Store Manager was already told about an open punch.
 *
 * `clock:notify-not-clocked-out` runs every five minutes and an open segment
 * stays open until somebody closes it, so without this it would repeat itself
 * all day. One alert per punch. Ours alone: not fillable on the model, so the
 * TCP sync (which fills by fillable) can neither write nor clear it.
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::table('tcp_work_segments', function (Blueprint $table) {
            $table->dateTime('clock_out_notified_at')->nullable()->after('last_seen_at');
        });
    }

    public function down(): void
    {
        Schema::table('tcp_work_segments', function (Blueprint $table) {
            $table->dropColumn('clock_out_notified_at');
        });
    }
};
