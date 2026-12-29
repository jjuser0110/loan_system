<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('daily_reports', 'expenses_a')) {
            Schema::table('daily_reports', function (Blueprint $table) {
                $table->decimal('expenses_a', 15, 2)->nullable()->after('payment');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('daily_reports', 'expenses_a')) {
            Schema::table('daily_reports', function (Blueprint $table) {
                $table->dropColumn('expenses_a');
            });
        }
    }
};
