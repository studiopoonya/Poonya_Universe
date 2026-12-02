<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Extras sold with a booking (prints, extra person, props…), managed by the admin
        Schema::create('addons', function (Blueprint $table) {
            $table->id();
            $table->string('name', 100);
            $table->string('description', 255)->nullable();
            $table->unsignedInteger('price');
            $table->unsignedTinyInteger('max_qty')->default(1); // 1 = yes/no, more = a quantity picker
            $table->boolean('is_active')->default(true);
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->timestamps();
        });

        // What a booking bought — name and price copied in, so later edits never change old invoices
        Schema::create('booking_addons', function (Blueprint $table) {
            $table->id();
            $table->foreignId('booking_id')->constrained()->cascadeOnDelete();
            $table->foreignId('addon_id')->nullable()->constrained()->nullOnDelete();
            $table->string('name', 100);
            $table->unsignedInteger('price');
            $table->unsignedTinyInteger('qty');
            $table->timestamps();
        });

        Schema::table('bookings', function (Blueprint $table) {
            $table->unsignedInteger('addons_amount')->default(0)->after('discount_amount');
            $table->timestamp('cancelled_at')->nullable()->after('confirmed_at');
            $table->string('cancelled_by', 20)->nullable()->after('cancelled_at'); // customer | admin
        });

        // Cancellation policy can refund only part of the money
        Schema::table('payments', function (Blueprint $table) {
            $table->unsignedInteger('refund_amount')->nullable()->after('cash_change');
            $table->timestamp('refunded_at')->nullable()->after('paid_at');
        });

        // Referral: each customer gets a personal code; a friend using it earns the owner a reward code
        Schema::table('promo_codes', function (Blueprint $table) {
            $table->string('kind', 10)->default('promo')->after('code'); // promo | referral | reward
            $table->string('owner_email')->nullable()->after('kind');
            $table->foreignId('source_booking_id')->nullable()->unique()->after('owner_email')
                ->constrained('bookings')->nullOnDelete(); // reward: the friend's booking that earned it
            $table->index(['kind', 'owner_email']);
        });

        Schema::create('activity_logs', function (Blueprint $table) {
            $table->id();
            $table->string('level', 10)->default('info'); // info | warning | error
            $table->string('action', 50);
            $table->string('description', 500);
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('actor', 120)->nullable(); // name shown in the log: admin name, "Customer", "Sistem"
            $table->nullableMorphs('subject');
            $table->json('properties')->nullable();
            $table->string('ip', 45)->nullable();
            $table->timestamp('created_at')->useCurrent()->index();
            $table->index(['level', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('activity_logs');
        Schema::table('promo_codes', function (Blueprint $table) {
            $table->dropForeign(['source_booking_id']);
            $table->dropUnique(['source_booking_id']);
            $table->dropIndex(['kind', 'owner_email']);
            $table->dropColumn(['kind', 'owner_email', 'source_booking_id']);
        });
        Schema::table('payments', function (Blueprint $table) {
            $table->dropColumn(['refund_amount', 'refunded_at']);
        });
        Schema::table('bookings', function (Blueprint $table) {
            $table->dropColumn(['addons_amount', 'cancelled_at', 'cancelled_by']);
        });
        Schema::dropIfExists('booking_addons');
        Schema::dropIfExists('addons');
    }
};
