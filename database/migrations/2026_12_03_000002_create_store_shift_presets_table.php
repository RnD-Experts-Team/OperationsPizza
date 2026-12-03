<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A store's own saved shift times ("Morning 10:00-15:00") so a manager adds a
 * shift in one click. Per store, because opening hours differ. The label is
 * the identity: saving an existing label replaces its times, which is also how
 * a preset is edited. An end before the start means the shift crosses midnight.
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::create('store_shift_presets', function (Blueprint $table) {
            $table->id();

            $table->unsignedBigInteger('store_id');
            $table->foreign('store_id')->references('id')->on('stores')->cascadeOnDelete();

            $table->string('label', 60);
            $table->time('start_time');
            $table->time('end_time');

            $table->timestamps();

            $table->unique(['store_id', 'label']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('store_shift_presets');
    }
};
