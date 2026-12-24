<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * KIP-42. Payment records must outlive the people and attempts they belong to:
 *  - deleting a customer no longer deletes the squads they hosted or joined,
 *    and with them everybody's payments;
 *  - a charge whose attempt was replaced gets its own row, so its refund can
 *    be retried;
 *  - payment_review_at marks a squad that is too old to become an order and
 *    needs a person.
 */
return new class extends Migration
{
    private const LINKS = ['squad_sessions' => 'host_id', 'squad_members' => 'customer_id'];

    public function up(): void
    {
        foreach (self::LINKS as $tableName => $column) {
            $this->relink($tableName, $column, nullable: true, onDelete: 'set null');
        }

        Schema::table('squad_sessions', function (Blueprint $table) {
            $table->timestamp('payment_review_at')->nullable();
        });

        Schema::create('squad_replaced_charges', function (Blueprint $table) {
            $table->id();
            $table->foreignId('squad_payment_id')->constrained('squad_payments')->cascadeOnDelete();
            $table->string('gateway_order_id', 64)->unique();
            $table->unsignedInteger('share_piasters');
            $table->string('gateway_stage', 20)->index();
            $table->string('refund_transaction_id', 64)->nullable();
            $table->unsignedInteger('refund_attempts')->default(0);
            $table->timestamp('refund_started_at')->nullable();
            $table->timestamp('refunded_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('squad_replaced_charges');

        Schema::table('squad_sessions', function (Blueprint $table) {
            $table->dropColumn('payment_review_at');
        });

        foreach (self::LINKS as $tableName => $column) {
            // Rows of deleted customers cannot get their customer back. Keep
            // them (and the column nullable) rather than delete payments.
            $orphans = DB::table($tableName)->whereNull($column)->exists();
            $this->relink($tableName, $column, nullable: $orphans, onDelete: 'cascade');
        }
    }

    private function relink(string $tableName, string $column, bool $nullable, string $onDelete): void
    {
        Schema::table($tableName, fn (Blueprint $table) => $table->dropForeign([$column]));

        Schema::table($tableName, function (Blueprint $table) use ($column, $nullable, $onDelete) {
            $table->unsignedBigInteger($column)->nullable($nullable)->change();
            $table->foreign($column)->references('id')->on('customers')->onDelete($onDelete);
        });
    }
};
