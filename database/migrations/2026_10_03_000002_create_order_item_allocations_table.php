<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('order_item_allocations', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('order_item_id');
            $table->unsignedBigInteger('order_id');
            $table->unsignedBigInteger('product_id');
            $table->unsignedBigInteger('vendor_id')->nullable();
            $table->string('company_code', 10);
            $table->unsignedBigInteger('grn_id')->nullable();
            $table->unsignedBigInteger('grn_item_id')->nullable();
            $table->unsignedBigInteger('live_sheet_id')->nullable();
            $table->unsignedBigInteger('wsp_revision_id')->nullable();
            $table->string('sku', 50)->nullable();
            $table->integer('qty');
            $table->decimal('vendor_wsp', 12, 2)->default(0);
            $table->decimal('commission_pct', 5, 2)->default(0);
            $table->decimal('sale_amount', 12, 2)->default(0);
            $table->decimal('commission_amount', 12, 2)->default(0);
            $table->decimal('net_payout', 12, 2)->default(0);
            $table->date('order_date')->nullable();
            $table->string('allocation_status', 20)->default('allocated'); // allocated, pending, fallback
            $table->string('allocation_source', 20)->default('fifo');      // fifo, fallback, manual
            $table->json('metadata')->nullable();
            $table->timestamp('allocated_at')->nullable();
            $table->timestamps();

            $table->index('order_item_id');
            $table->index('order_id');
            $table->index('product_id');
            $table->index('vendor_id');
            $table->index('company_code');
            $table->index('grn_id');
            $table->index('grn_item_id');
            $table->index('live_sheet_id');
            $table->index('allocation_status');
            $table->index(['vendor_id', 'company_code', 'order_date'], 'oia_payout_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('order_item_allocations');
    }
};
