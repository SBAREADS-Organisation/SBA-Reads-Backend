<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Print-on-demand, second round:
 *  - the hub's quality check (and packing) before a copy ships, and late-order alerts
 *  - courier and tracking details, pre-orders (ships from a date), group orders, author and proof copies
 *  - paperback discount codes, affiliate links, and ISBNs supplied by SBA Reads
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->timestamp('paid_at')->nullable();
            $table->date('ships_from')->nullable();
            $table->timestamp('qc_passed_at')->nullable();
            $table->timestamp('late_alerted_at')->nullable();
            // reader (null), author (author or proof copies at print cost)
            $table->string('print_kind', 20)->nullable();
            // quality check, courier, organisation and discount details
            $table->json('print_meta')->nullable();
        });
        Schema::table('order_items', function (Blueprint $table) {
            $table->decimal('discount_amount', 12, 2)->default(0);
            $table->foreignId('affiliate_user_id')->nullable();
            $table->decimal('affiliate_amount', 12, 2)->default(0);
        });
        Schema::table('print_editions', function (Blueprint $table) {
            $table->timestamp('release_at')->nullable();
            $table->unsignedTinyInteger('affiliate_percent')->default(0);
            $table->string('isbn_source', 10)->nullable();
        });
        Schema::create('print_discounts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('print_edition_id')->constrained()->cascadeOnDelete();
            $table->string('code', 40)->unique();
            $table->unsignedTinyInteger('percent');
            $table->unsignedInteger('max_uses')->nullable();
            $table->unsignedInteger('used_count')->default(0);
            $table->timestamp('expires_at')->nullable();
            $table->boolean('active')->default(true);
            $table->timestamps();
        });
        Schema::create('print_affiliates', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->unique()->constrained()->cascadeOnDelete();
            $table->string('code', 20)->unique();
            $table->timestamps();
        });
        Schema::create('print_isbns', function (Blueprint $table) {
            $table->id();
            $table->string('isbn', 13)->unique();
            $table->foreignId('print_edition_id')->nullable()->unique();
            $table->timestamp('assigned_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('print_isbns');
        Schema::dropIfExists('print_affiliates');
        Schema::dropIfExists('print_discounts');
        Schema::table('print_editions', function (Blueprint $table) {
            $table->dropColumn(['release_at', 'affiliate_percent', 'isbn_source']);
        });
        Schema::table('order_items', function (Blueprint $table) {
            $table->dropColumn(['discount_amount', 'affiliate_user_id', 'affiliate_amount']);
        });
        Schema::table('orders', function (Blueprint $table) {
            $table->dropColumn(['paid_at', 'ships_from', 'qc_passed_at', 'late_alerted_at', 'print_kind', 'print_meta']);
        });
    }
};
