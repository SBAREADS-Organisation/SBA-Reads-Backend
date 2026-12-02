<?php

use App\Services\Bookstore\BookstoreService;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Log;

/**
 * Loads the SBA Reads Bookstore's book list (341 printed books from the old shop) into the live site.
 * Re-running is safe: books are matched by their ref and updated, never duplicated, and stock that staff
 * have already set is kept. Each new edition starts with 5 copies; staff correct counts in the admin panel.
 * Covers are uploaded separately in Admin > Bookstore > Import & covers.
 */
return new class extends Migration
{
    public function up(): void
    {
        // Test databases start empty; the bookstore tests create their own books.
        if (app()->environment('testing')) {
            return;
        }

        $rows = BookstoreService::readCsv(database_path('data/bookstore-import.csv'));
        if (! $rows) {
            Log::warning('Bookstore import skipped: database/data/bookstore-import.csv is missing or empty.');

            return;
        }

        // In batches, each saved on its own, so a very large sheet never holds one long transaction.
        $service = app(BookstoreService::class);
        $offset = 0;
        $books = 0;
        do {
            $report = $service->import($rows, 5, false, $offset, 40);
            $books += $report['books'];
            $offset = $report['next_offset'];
        } while ($offset !== null);

        Log::info("Bookstore import: {$books} books loaded from database/data/bookstore-import.csv.");
    }

    public function down(): void
    {
        // Imported books are kept: they may already have orders. Hide or remove them in the admin panel.
    }
};
