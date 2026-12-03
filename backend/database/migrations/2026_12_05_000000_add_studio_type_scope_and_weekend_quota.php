<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * - Add-ons and promo codes can be limited to one kind of studio (null = every studio)
 * - A photobox can sell a different number of sessions per hour on weekends
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('addons', fn (Blueprint $t) => $t->string('studio_type', 20)->nullable()->after('max_qty'));
        Schema::table('promo_codes', fn (Blueprint $t) => $t->string('studio_type', 20)->nullable()->after('kind'));
        Schema::table('studios', fn (Blueprint $t) => $t->unsignedSmallInteger('weekend_session_quota')->nullable()->after('session_quota'));
    }

    public function down(): void
    {
        Schema::table('addons', fn (Blueprint $t) => $t->dropColumn('studio_type'));
        Schema::table('promo_codes', fn (Blueprint $t) => $t->dropColumn('studio_type'));
        Schema::table('studios', fn (Blueprint $t) => $t->dropColumn('weekend_session_quota'));
    }
};
