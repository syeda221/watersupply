<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        if (Schema::hasTable('vendor_ledgers') && !Schema::hasColumn('vendor_ledgers', 'description')) {
            Schema::table('vendor_ledgers', function (Blueprint $table) {
                $table->text('description')->nullable()->after('closing_balance');
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (Schema::hasTable('vendor_ledgers') && Schema::hasColumn('vendor_ledgers', 'description')) {
            Schema::table('vendor_ledgers', function (Blueprint $table) {
                $table->dropColumn('description');
            });
        }
    }
};
