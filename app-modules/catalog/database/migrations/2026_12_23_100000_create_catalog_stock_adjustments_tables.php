<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('catalog_stock_adjustments', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->constrained('organization_organizations')->restrictOnDelete();
            $table->string('mode', 20);
            $table->text('reason');
            // none when no line changed anything
            $table->uuid('inventory_transaction_id')->nullable();
            $table->foreignUuid('created_by')
                ->nullable()
                ->constrained('iam_member_roles')
                ->nullOnDelete();
            $table->timestamp('created_at')->nullable();

            $table->unique(['organization_id', 'id'], 'catalog_stock_adjustments_org_id_unique');
            $table->index(['organization_id', 'created_at'], 'catalog_stock_adjustments_history_index');
            $table->index('inventory_transaction_id');
            $table->index('created_by');
            $table->foreign(['organization_id', 'inventory_transaction_id'], 'catalog_stock_adjustments_inventory_transaction_foreign')
                ->references(['organization_id', 'id'])->on('inventory_transactions')->restrictOnDelete();
        });

        Schema::create('catalog_stock_adjustment_lines', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->constrained('organization_organizations')->restrictOnDelete();
            $table->uuid('stock_adjustment_id');
            $table->uuid('stock_location_id');
            $table->string('catalog_item_type', 50);
            $table->uuid('catalog_item_id');
            $table->unsignedInteger('position');
            $table->bigInteger('quantity_before');
            $table->bigInteger('quantity_after');
            $table->string('display_unit_code', 100);
            // of the goods that entered, negative when they left
            $table->bigInteger('cost');
            $table->char('currency_code', 3);

            $table->unique(['organization_id', 'stock_adjustment_id', 'stock_location_id', 'catalog_item_id'], 'catalog_stock_adjustment_lines_item_unique');
            $table->index(['stock_adjustment_id', 'position'], 'catalog_stock_adjustment_lines_position_index');
            $table->index('stock_location_id');
            $table->index(['catalog_item_type', 'catalog_item_id'], 'catalog_stock_adjustment_lines_catalog_item_index');
            $table->index('catalog_item_id');
            $table->index('display_unit_code');
            $table->index('currency_code');
            $table->foreign(['organization_id', 'stock_adjustment_id'], 'catalog_stock_adjustment_lines_adjustment_foreign')
                ->references(['organization_id', 'id'])->on('catalog_stock_adjustments')->cascadeOnDelete();
            $table->foreign(['organization_id', 'stock_location_id'], 'catalog_stock_adjustment_lines_location_foreign')
                ->references(['organization_id', 'id'])->on('catalog_stock_locations')->restrictOnDelete();
            $table->foreign(['organization_id', 'catalog_item_id', 'catalog_item_type'], 'catalog_stock_adjustment_lines_item_foreign')
                ->references(['organization_id', 'id', 'item_type'])->on('catalog_items')->restrictOnDelete();
            $table->foreign('display_unit_code')->references('code')->on('master_units')->restrictOnDelete();
            $table->foreign('currency_code')->references('code')->on('master_currencies')->restrictOnDelete();
        });

        DB::statement('ALTER TABLE catalog_stock_adjustment_lines ADD CONSTRAINT catalog_stock_adjustment_lines_quantities_check CHECK (quantity_before >= 0 AND quantity_after >= 0)');
    }

    public function down(): void
    {
        Schema::dropIfExists('catalog_stock_adjustment_lines');
        Schema::dropIfExists('catalog_stock_adjustments');
    }
};
