<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Authors are paid automatically every week unless they switch it off (like Selar). */
    public function up(): void
    {
        if (! Schema::hasColumn('users', 'weekly_payout')) {
            Schema::table('users', function (Blueprint $table) {
                $table->boolean('weekly_payout')->default(true);
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('users', 'weekly_payout')) {
            Schema::table('users', function (Blueprint $table) {
                $table->dropColumn('weekly_payout');
            });
        }
    }
};
