<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\{DB, Schema};

/** Several photos per studio (a sliding banner on the booking page); the first one stays in thumbnail_url as the cover. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('studios', fn (Blueprint $t) => $t->json('gallery')->nullable()->after('thumbnail_url'));

        // Existing studios: their one photo becomes the first of the gallery
        DB::table('studios')->whereNotNull('thumbnail_url')->get(['id', 'thumbnail_url'])
            ->each(fn ($s) => DB::table('studios')->where('id', $s->id)->update(['gallery' => json_encode([$s->thumbnail_url])]));
    }

    public function down(): void
    {
        Schema::table('studios', fn (Blueprint $t) => $t->dropColumn('gallery'));
    }
};
