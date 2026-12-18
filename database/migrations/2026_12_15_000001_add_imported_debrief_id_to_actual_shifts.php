<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Which old debrief (from the Data service) an absence was imported from, so
 * importing the same debrief twice records nothing the second time.
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::table('actual_shifts', function (Blueprint $table) {
            $table->unsignedBigInteger('imported_debrief_id')->nullable()->unique()->after('called_off_at');
        });
    }

    public function down(): void
    {
        Schema::table('actual_shifts', function (Blueprint $table) {
            $table->dropUnique(['imported_debrief_id']);
            $table->dropColumn('imported_debrief_id');
        });
    }
};
