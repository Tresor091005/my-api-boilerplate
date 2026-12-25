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
        Schema::create('sale_returns', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')
                ->constrained('organization_organizations')
                ->restrictOnDelete();
            $table->uuid('sale_id');
            $table->string('number', 50);
            $table->string('status', 30)->default('draft');
            $table->string('reason', 500);
            $table->uuid('in_transaction_id')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->foreignUuid('completed_by')
                ->nullable()
                ->constrained('iam_member_roles')
                ->nullOnDelete();
            $table->timestamp('cancelled_at')->nullable();
            $table->foreignUuid('cancelled_by')
                ->nullable()
                ->constrained('iam_member_roles')
                ->nullOnDelete();
            $table->string('cancellation_reason', 500)->nullable();
            $table->foreignUuid('created_by')
                ->nullable()
                ->constrained('iam_member_roles')
                ->nullOnDelete();
            $table->timestamps();

            $table->unique(['organization_id', 'id'], 'sale_returns_organization_id_id_unique');
            $table->unique(['organization_id', 'number'], 'sale_returns_organization_number_unique');
            $table->index(['organization_id', 'sale_id', 'created_at'], 'sale_returns_sale_created_at_index');
            $table->index('completed_by', 'sale_returns_completed_by_index');
            $table->index('cancelled_by', 'sale_returns_cancelled_by_index');
            $table->index('created_by', 'sale_returns_created_by_index');
            $table->foreign(['organization_id', 'sale_id'], 'sale_returns_sale_foreign')
                ->references(['organization_id', 'id'])
                ->on('sale_sales')
                ->restrictOnDelete();
        });

        DB::statement("ALTER TABLE sale_returns ADD CONSTRAINT sale_returns_status_check CHECK (status IN ('draft', 'completed', 'cancelled'))");

        // quantities in the base unit of the sale line; no warehouse for an item that tracks no stock
        Schema::create('sale_return_lines', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')
                ->constrained('organization_organizations')
                ->restrictOnDelete();
            $table->uuid('return_id');
            $table->uuid('sale_line_id');
            // the warehouse the goods come back to
            $table->uuid('stock_location_id')->nullable();
            // the delivery and the lot they came from, when known
            $table->uuid('fulfillment_id')->nullable();
            $table->uuid('stock_id')->nullable();
            $table->bigInteger('quantity');
            // minor units of the functional currency, once completed
            $table->bigInteger('total_cost')->nullable();
            $table->timestamps();

            $table->unique(['organization_id', 'id'], 'sale_return_lines_organization_id_id_unique');
            $table->index(['organization_id', 'return_id'], 'sale_return_lines_return_index');
            $table->index(['organization_id', 'sale_line_id'], 'sale_return_lines_sale_line_index');
            $table->index(['organization_id', 'stock_location_id'], 'sale_return_lines_stock_location_index');
            $table->index(['organization_id', 'fulfillment_id'], 'sale_return_lines_fulfillment_index');
            $table->foreign(['organization_id', 'return_id'], 'sale_return_lines_return_foreign')
                ->references(['organization_id', 'id'])
                ->on('sale_returns')
                ->cascadeOnDelete();
            $table->foreign(['organization_id', 'sale_line_id'], 'sale_return_lines_sale_line_foreign')
                ->references(['organization_id', 'id'])
                ->on('sale_lines')
                ->restrictOnDelete();
            $table->foreign(['organization_id', 'stock_location_id'], 'sale_return_lines_stock_location_foreign')
                ->references(['organization_id', 'id'])
                ->on('catalog_stock_locations')
                ->restrictOnDelete();
            $table->foreign(['organization_id', 'fulfillment_id'], 'sale_return_lines_fulfillment_foreign')
                ->references(['organization_id', 'id'])
                ->on('sale_fulfillments')
                ->restrictOnDelete();
        });

        DB::statement('ALTER TABLE sale_return_lines ADD CONSTRAINT sale_return_lines_quantity_check CHECK (quantity > 0 AND quantity <= 999999999999999999)');
        DB::statement('ALTER TABLE sale_return_lines ADD CONSTRAINT sale_return_lines_total_cost_check CHECK (total_cost IS NULL OR total_cost >= 0)');
        DB::statement('ALTER TABLE sale_return_lines ADD CONSTRAINT sale_return_lines_stock_check CHECK (stock_id IS NULL OR fulfillment_id IS NOT NULL)');
        DB::statement('CREATE UNIQUE INDEX sale_return_lines_goods_unique ON sale_return_lines (organization_id, return_id, sale_line_id, stock_location_id, fulfillment_id, stock_id) NULLS NOT DISTINCT');

        // what a completed return took back of each delivery, lot by lot: it tells what already came back
        Schema::create('sale_return_line_origins', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')
                ->constrained('organization_organizations')
                ->restrictOnDelete();
            $table->uuid('return_line_id');
            $table->uuid('fulfillment_line_id');
            // the inventory movement that took the lot out; none when no stock moved
            $table->uuid('out_movement_id')->nullable();
            $table->bigInteger('quantity');
            $table->bigInteger('total_cost')->nullable();
            // the piece of the movement's breakdown that came back
            $table->jsonb('cost_breakdown')->nullable();
            $table->timestamps();

            $table->index(['organization_id', 'return_line_id'], 'sale_return_line_origins_return_line_index');
            $table->index(['organization_id', 'fulfillment_line_id'], 'sale_return_line_origins_fulfillment_line_index');
            $table->foreign(['organization_id', 'return_line_id'], 'sale_return_line_origins_return_line_foreign')
                ->references(['organization_id', 'id'])
                ->on('sale_return_lines')
                ->cascadeOnDelete();
            $table->foreign(['organization_id', 'fulfillment_line_id'], 'sale_return_line_origins_fulfillment_line_foreign')
                ->references(['organization_id', 'id'])
                ->on('sale_fulfillment_lines')
                ->restrictOnDelete();
        });

        DB::statement('ALTER TABLE sale_return_line_origins ADD CONSTRAINT sale_return_line_origins_quantity_check CHECK (quantity > 0 AND quantity <= 999999999999999999)');
        DB::statement('ALTER TABLE sale_return_line_origins ADD CONSTRAINT sale_return_line_origins_cost_check CHECK ((out_movement_id IS NULL) = (total_cost IS NULL) AND (out_movement_id IS NULL) = (cost_breakdown IS NULL) AND (total_cost IS NULL OR total_cost >= 0))');
    }

    public function down(): void
    {
        Schema::dropIfExists('sale_return_line_origins');
        Schema::dropIfExists('sale_return_lines');
        Schema::dropIfExists('sale_returns');
    }
};
