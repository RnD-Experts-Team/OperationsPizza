<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Calling off, and why.
 *
 * `absence_reasons` is one list for every store, edited by the head. A reason is
 * retired (`is_active` = false), never deleted, so an absence recorded last year
 * still says why. `actual_shifts` gains the reason and when the employee told us
 * (`called_off_at`, UTC; empty for a no call, no show). Rows that were marked
 * absent before this stay without a reason.
 *
 * `shift_assignments.covers_assignment_id` links a cover to the assignment they
 * cover. That assignment is `released` and keeps its absence, so a call-off is
 * never lost by finding someone to take the shift.
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::create('absence_reasons', function (Blueprint $table) {
            $table->id();
            $table->string('name', 120)->unique();
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        $now = now();

        DB::table('absence_reasons')->insert(array_map(
            fn (string $name, int $index) => [
                'name' => $name,
                'sort_order' => $index + 1,
                'is_active' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ],
            ['Sick', 'Emergency', 'Personal', 'No call no show', 'Other'],
            range(0, 4)
        ));

        Schema::table('actual_shifts', function (Blueprint $table) {
            $table->foreignId('absence_reason_id')->nullable()->after('review_state')
                ->constrained('absence_reasons')->restrictOnDelete();
            $table->dateTime('called_off_at')->nullable()->after('absence_reason_id');
        });

        Schema::table('shift_assignments', function (Blueprint $table) {
            $table->unsignedBigInteger('covers_assignment_id')->nullable()->after('status');
            $table->foreign('covers_assignment_id')->references('id')->on('shift_assignments')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('shift_assignments', function (Blueprint $table) {
            $table->dropForeign(['covers_assignment_id']);
            $table->dropColumn('covers_assignment_id');
        });

        Schema::table('actual_shifts', function (Blueprint $table) {
            $table->dropConstrainedForeignId('absence_reason_id');
            $table->dropColumn('called_off_at');
        });

        Schema::dropIfExists('absence_reasons');
    }
};
