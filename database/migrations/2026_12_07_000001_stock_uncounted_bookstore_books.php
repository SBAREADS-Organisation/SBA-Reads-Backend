<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Gives every bookstore edition that still shows 0 copies, and has never been ordered, 5 copies, so the
 * whole shelf can be bought while staff count the real stock. Counts staff have entered (anything above 0)
 * and editions that have sold or have orders waiting are left as they are.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (app()->environment('testing')) {
            return;
        }

        $updated = DB::table('bookstore_formats')
            ->where('stock_quantity', 0)
            ->where('stock_reserved', 0)
            ->whereNotExists(fn ($q) => $q->select(DB::raw(1))
                ->from('order_items')
                ->whereColumn('order_items.bookstore_format_id', 'bookstore_formats.id'))
            ->update(['stock_quantity' => 5, 'updated_at' => now()]);

        Log::info("Bookstore: {$updated} uncounted editions set to 5 copies.");
    }

    public function down(): void
    {
        // Counts may have changed since; staff correct them in the admin panel.
    }
};
