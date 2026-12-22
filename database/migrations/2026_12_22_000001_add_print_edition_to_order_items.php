<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** A paperback order line remembers which printed edition was bought and what one copy cost to print then. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('order_items', function (Blueprint $table) {
            $table->foreignId('print_edition_id')->nullable()->after('bookstore_format_id')->constrained('print_editions')->nullOnDelete();
            $table->decimal('unit_print_cost', 12, 2)->nullable()->after('print_edition_id');
        });
    }

    public function down(): void
    {
        Schema::table('order_items', function (Blueprint $table) {
            $table->dropConstrainedForeignId('print_edition_id');
            $table->dropColumn('unit_print_cost');
        });
    }
};
