<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // People who clock in on the studio tablet; they don't need a login account
        Schema::create('employees', function (Blueprint $table) {
            $table->id();
            $table->string('name', 100);
            $table->string('position', 100)->nullable();
            $table->string('pin'); // hashed
            $table->json('schedule')->nullable(); // {"1": {"start": "10:00", "end": "18:00"}, ...}, 1 = Monday; no key = day off
            $table->date('active_from'); // workdays before this don't count
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('attendances', function (Blueprint $table) {
            $table->id();
            $table->foreignId('employee_id')->constrained()->restrictOnDelete();
            $table->date('date');
            $table->string('status', 10)->default('present'); // present, izin, sakit, absent
            $table->dateTime('clock_in_at')->nullable();
            $table->dateTime('clock_out_at')->nullable();
            $table->string('clock_in_photo')->nullable();
            $table->string('clock_out_photo')->nullable();
            // Working hours as they were that day, so changing the schedule later doesn't change history
            $table->string('scheduled_start', 5)->nullable();
            $table->string('scheduled_end', 5)->nullable();
            $table->unsignedSmallInteger('late_minutes')->default(0);
            $table->string('note')->nullable();
            $table->string('edited_by')->nullable(); // admin who corrected it by hand
            $table->timestamps();
            $table->unique(['employee_id', 'date']);
            $table->index('date');
        });

        Schema::create('attendance_devices', function (Blueprint $table) {
            $table->id();
            $table->string('name', 60);
            $table->string('token_hash', 64)->unique();
            $table->dateTime('last_used_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('attendance_devices');
        Schema::dropIfExists('attendances');
        Schema::dropIfExists('employees');
    }
};
