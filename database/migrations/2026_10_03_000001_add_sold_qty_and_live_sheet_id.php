<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Add sold_qty to grn_items
        if (!Schema::hasColumn('grn_items', 'sold_qty')) {
            Schema::table('grn_items', function (Blueprint $table) {
                $table->integer('sold_qty')->default(0)->after('received_quantity');
            });
        }

        // Add live_sheet_id to grn (direct link)
        if (!Schema::hasColumn('grn', 'live_sheet_id')) {
            Schema::table('grn', function (Blueprint $table) {
                $table->unsignedBigInteger('live_sheet_id')->nullable()->after('shipment_id');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('grn_items', 'sold_qty')) {
            Schema::table('grn_items', function (Blueprint $table) {
                $table->dropColumn('sold_qty');
            });
        }

        if (Schema::hasColumn('grn', 'live_sheet_id')) {
            Schema::table('grn', function (Blueprint $table) {
                $table->dropColumn('live_sheet_id');
            });
        }
    }
};
