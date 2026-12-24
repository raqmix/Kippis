<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * KIP-42 squad split pay. `status` (what the member sees) stays as it was;
 * `gateway_stage` records where the money is, see SquadPayment::STAGE_*.
 * Rows from before this migration have a null stage, read as "ready".
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('squad_payments', function (Blueprint $table) {
            $table->string('gateway_stage', 20)->nullable()->index();
            $table->string('auth_transaction_id', 64)->nullable();
            $table->timestamp('charge_started_at')->nullable();
            $table->timestamp('gateway_checked_at')->nullable();
            $table->timestamp('refund_started_at')->nullable();
            $table->unsignedInteger('refund_attempts')->default(0);
        });

        Schema::table('squad_cart_items', function (Blueprint $table) {
            $table->string('item_type', 20)->default('product');
            $table->unsignedBigInteger('ref_id')->nullable();
            $table->string('name')->nullable();
            $table->json('configuration')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('squad_cart_items', function (Blueprint $table) {
            $table->dropColumn(['item_type', 'ref_id', 'name', 'configuration']);
        });

        Schema::table('squad_payments', function (Blueprint $table) {
            $table->dropIndex(['gateway_stage']);
            $table->dropColumn([
                'gateway_stage', 'auth_transaction_id', 'charge_started_at',
                'gateway_checked_at', 'refund_started_at', 'refund_attempts',
            ]);
        });
    }
};
