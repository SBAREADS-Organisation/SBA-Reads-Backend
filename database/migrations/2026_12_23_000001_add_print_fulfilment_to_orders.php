<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Following a paperback through the hub without new order statuses (the apps filter orders by status):
 * shipping is recorded as a date and a courier note while the order stays "processing", and a refund is
 * recorded on the cancelled order. Each paperback line keeps the files the reader paid for, so the hub
 * prints those even if the author uploads new ones later.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->timestamp('shipped_at')->nullable();
            $table->string('shipping_note', 255)->nullable();
            $table->timestamp('refunded_at')->nullable();
            $table->string('cancel_reason', 500)->nullable();
        });
        Schema::table('order_items', function (Blueprint $table) {
            $table->json('print_files')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dropColumn(['shipped_at', 'shipping_note', 'refunded_at', 'cancel_reason']);
        });
        Schema::table('order_items', function (Blueprint $table) {
            $table->dropColumn('print_files');
        });
    }
};
