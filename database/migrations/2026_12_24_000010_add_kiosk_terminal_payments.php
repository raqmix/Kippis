<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * KIP-43. Card payments taken on the terminal next to the kiosk.
 *
 * Additive only: orders.payment_channel stays NULL for every other order.
 * One row per attempt to take money; a full card number is never stored.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->string('payment_channel', 20)->nullable()->after('payment_method_id');
            $table->index(['payment_channel', 'status'], 'orders_payment_channel_status_index');
            // Times the settle job sent a paid order to Foodics again.
            $table->unsignedTinyInteger('foodics_repushes')->default(0);
        });

        Schema::create('kiosk_terminal_payments', function (Blueprint $table) {
            $table->id();
            // The record of the money outlives a force-deleted order or store.
            $table->foreignId('order_id')->nullable()->constrained('orders')->nullOnDelete();
            $table->foreignId('store_id')->nullable()->constrained('stores')->nullOnDelete();
            $table->string('attempt_id', 36)->unique();
            $table->string('driver', 50);
            $table->unsignedInteger('amount_expected')->comment('Order total in piasters');
            $table->unsignedInteger('amount_reported')->nullable()->comment('Piasters, as the terminal said');
            // started | approved | declined | cancelled | timed_out | unknown
            $table->string('status', 20)->default('started');
            $table->string('source', 20)->nullable()->comment('terminal | staff');
            $table->string('reference', 100)->nullable();
            $table->string('rrn', 100)->nullable();
            $table->string('auth_code', 100)->nullable();
            $table->string('card_brand', 100)->nullable();
            $table->string('card_last4', 4)->nullable();
            $table->string('terminal_id', 100)->nullable();
            $table->string('message', 255)->nullable();
            $table->boolean('needs_refund')->default(false)->index();
            $table->timestamp('resolved_at')->nullable();
            $table->timestamp('unresolved_alerted_at')->nullable();
            $table->timestamps();

            $table->index(['status', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('kiosk_terminal_payments');

        Schema::table('orders', function (Blueprint $table) {
            $table->dropIndex('orders_payment_channel_status_index');
            $table->dropColumn(['payment_channel', 'foodics_repushes']);
        });
    }
};
