<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** An "extra person" add-on: each one bought lets one more person in (studio cards show "2–6 orang"). */
    public function up(): void
    {
        Schema::table('addons', function (Blueprint $table) {
            $table->boolean('adds_people')->default(false)->after('studio_type');
        });
    }

    public function down(): void
    {
        Schema::table('addons', function (Blueprint $table) {
            $table->dropColumn('adds_people');
        });
    }
};
