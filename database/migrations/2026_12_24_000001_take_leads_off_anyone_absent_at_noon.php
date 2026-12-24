<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The daily attendance check on the people who get leads.
 *
 * `users.hrms_code` is somebody's employee code in the HRMS, which reads the
 * attendance machine. Without one they are never checked.
 *
 * `lead_attendances` holds one row per person per day, written once by
 * leads:check-attendance: whether they had checked in by the cut-off, when, and
 * how many leads were taken off them. Somebody `missing` gets no new leads for
 * the rest of that day. `date` and `checked_in_at` ("HH:MM") are on the
 * institute's clock.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('hrms_code', 20)->nullable();
        });

        Schema::create('lead_attendances', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->date('date');
            $table->string('status', 10);
            $table->string('checked_in_at', 5)->nullable();
            $table->unsignedInteger('leads_moved')->default(0);
            $table->timestamps();

            $table->unique(['user_id', 'date']);
            $table->index('date');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('lead_attendances');

        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('hrms_code');
        });
    }
};
