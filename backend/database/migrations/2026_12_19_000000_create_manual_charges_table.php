<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** "QRIS Manual": payments the team asks for outside a booking (a frame, extra prints on the spot…). */
    public function up(): void
    {
        Schema::create('manual_charges', function (Blueprint $table) {
            $table->id();
            $table->string('order_id', 64)->unique();
            $table->string('note', 150); // what it's for, typed by the team
            $table->string('provider', 20);
            $table->string('gateway_ref')->nullable();
            $table->unsignedInteger('amount');
            $table->enum('status', ['pending', 'paid', 'failed'])->default('pending');
            $table->string('method', 64)->nullable();
            // Kept so a code can be shown again after a refresh
            $table->text('qr_string')->nullable();
            $table->string('payment_token')->nullable();
            $table->text('payment_url')->nullable();
            $table->json('gateway_payload')->nullable();
            $table->dateTime('expires_at')->nullable();
            $table->dateTime('paid_at')->nullable()->index();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('manual_charges');
    }
};
