<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The SBA Reads Bookstore: printed books sold on the website only. They live in the books table,
 * marked is_bookstore, and are kept out of every app and ebook listing.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('books', function (Blueprint $table) {
            $table->boolean('is_bookstore')->default(false)->index();
            $table->string('display_author')->nullable();      // the writer's name; bookstore books aren't owned by their writers
            $table->string('bookstore_ref', 64)->nullable()->unique(); // stable id from the import sheet, so re-imports update
            $table->string('cover_file')->nullable();           // the cover's file name from the import, used to match uploads
        });

        // Each printed edition (Paperback, Hardback...) with its own prices and stock.
        Schema::create('bookstore_formats', function (Blueprint $table) {
            $table->id();
            $table->foreignId('book_id')->constrained()->cascadeOnDelete();
            $table->string('name', 40);
            $table->decimal('price_ngn', 12, 2);
            $table->decimal('price_usd', 10, 2)->nullable();
            $table->unsignedInteger('stock_quantity')->default(0);
            $table->unsignedInteger('stock_reserved')->default(0); // held by orders waiting for payment
            $table->unsignedSmallInteger('position')->default(0);
            $table->timestamps();
            $table->unique(['book_id', 'name']);
        });

        Schema::table('orders', function (Blueprint $table) {
            $table->string('channel', 20)->nullable()->index(); // "bookstore" for website bookstore orders
        });

        Schema::table('order_items', function (Blueprint $table) {
            $table->foreignId('bookstore_format_id')->nullable()->constrained('bookstore_formats')->nullOnDelete();
            $table->string('format_name', 40)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('order_items', function (Blueprint $table) {
            $table->dropConstrainedForeignId('bookstore_format_id');
            $table->dropColumn('format_name');
        });
        Schema::table('orders', fn (Blueprint $table) => $table->dropColumn('channel'));
        Schema::dropIfExists('bookstore_formats');
        Schema::table('books', function (Blueprint $table) {
            $table->dropUnique(['bookstore_ref']);
            $table->dropColumn(['is_bookstore', 'display_author', 'bookstore_ref', 'cover_file']);
        });
    }
};
