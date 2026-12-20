<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The authors' money ledger. Every change to what an author is owed is one row that is never edited or
 * deleted: a sale adds, a withdrawal subtracts, a refund or a failed withdrawal adds a correcting row.
 * A balance is the sum of the rows. For now it runs in shadow mode (see App\Services\Ledger\Ledger).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ledger_entries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->index();
            $table->string('wallet', 8);               // ngn: the naira wallet; usd: dollar earnings paid on request
            $table->bigInteger('amount_minor');        // kobo or cents; positive adds to the balance, negative takes away
            $table->string('kind', 24);                // earning, payout, reversal
            $table->string('source_type', 24);         // transaction, payout_request
            $table->string('source_id', 64);
            $table->unsignedInteger('seq');            // 1, 2, 3... per source: each later change adds a row
            $table->timestamp('occurred_at');          // when the money event happened, in UTC (earnings clear after the hold from here)
            $table->string('note')->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->unique(['source_type', 'source_id', 'wallet', 'seq']);
            $table->index(['user_id', 'wallet', 'occurred_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ledger_entries');
    }
};
