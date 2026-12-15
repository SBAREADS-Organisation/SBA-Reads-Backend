<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Dollar withdrawals can now be sent automatically: keep the Stripe transfer and why one is waiting. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payout_requests', function (Blueprint $table) {
            $table->string('transfer_id')->nullable()->after('status');
            // awaiting_funds (sent automatically once Stripe has the money) or review (the team decides).
            $table->string('hold_reason')->nullable()->after('transfer_id');
        });
    }

    public function down(): void
    {
        Schema::table('payout_requests', function (Blueprint $table) {
            $table->dropColumn(['transfer_id', 'hold_reason']);
        });
    }
};
