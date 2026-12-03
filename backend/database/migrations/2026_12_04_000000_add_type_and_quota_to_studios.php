<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Two kinds of studio:
 *  - studio:   self photo studio, booked by length (30-minute sessions back to back, one customer at a time)
 *  - photobox: customers pick a day + arrival hour and buy N photobox sessions; several customers
 *              share an hour up to `session_quota` sessions
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('studios', function (Blueprint $table) {
            $table->string('type', 20)->default('studio')->after('slug');
            $table->unsignedSmallInteger('session_quota')->nullable()->after('capacity'); // photobox: sessions per hour
        });
    }

    public function down(): void
    {
        Schema::table('studios', function (Blueprint $table) {
            $table->dropColumn(['type', 'session_quota']);
        });
    }
};
