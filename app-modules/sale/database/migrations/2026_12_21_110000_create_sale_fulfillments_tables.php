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
        // what completed fulfillments delivered, in the base unit like `quantity`
        Schema::table('sale_lines', function (Blueprint $table): void {
            $table->bigInteger('delivered_quantity')->default(0)->after('quantity');
        });
        DB::statement('ALTER TABLE sale_lines ADD CONSTRAINT sale_lines_delivered_quantity_check CHECK (delivered_quantity >= 0 AND delivered_quantity <= quantity)');

        // every line wholly delivered, set as fulfillments complete
        Schema::table('sale_sales', function (Blueprint $table): void {
            $table->boolean('is_fully_delivered')->default(false)->after('total');
            $table->index(['organization_id', 'is_fully_delivered', 'created_at'], 'sale_sales_fully_delivered_created_at_index');
        });

        Schema::create('sale_fulfillments', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')
                ->constrained('organization_organizations')
                ->restrictOnDelete();
            $table->uuid('sale_id');
            $table->string('number', 50);
            $table->string('status', 30)->default('draft');
            // the block a `progress_billing` fulfillment holds while ready
            $table->uuid('block_transaction_id')->nullable();
            $table->uuid('out_transaction_id')->nullable();
            $table->timestamp('ready_at')->nullable();
            $table->foreignUuid('ready_by')
                ->nullable()
                ->constrained('iam_member_roles')
                ->nullOnDelete();
            $table->timestamp('completed_at')->nullable();
            $table->foreignUuid('completed_by')
                ->nullable()
                ->constrained('iam_member_roles')
                ->nullOnDelete();
            // a completed fulfillment recorded by mistake, erased: its goods come back to the stock
            $table->timestamp('cancelled_at')->nullable();
            $table->foreignUuid('cancelled_by')
                ->nullable()
                ->constrained('iam_member_roles')
                ->nullOnDelete();
            $table->string('cancellation_reason', 500)->nullable();
            // why goods were lost on the way, given at completion when some were
            $table->string('loss_reason', 500)->nullable();
            $table->foreignUuid('created_by')
                ->nullable()
                ->constrained('iam_member_roles')
                ->nullOnDelete();
            $table->timestamps();

            $table->unique(['organization_id', 'id'], 'sale_fulfillments_organization_id_id_unique');
            $table->unique(['organization_id', 'number'], 'sale_fulfillments_organization_number_unique');
            $table->index(['organization_id', 'sale_id', 'created_at'], 'sale_fulfillments_sale_created_at_index');
            $table->index('ready_by', 'sale_fulfillments_ready_by_index');
            $table->index('completed_by', 'sale_fulfillments_completed_by_index');
            $table->index('cancelled_by', 'sale_fulfillments_cancelled_by_index');
            $table->index('created_by', 'sale_fulfillments_created_by_index');
            $table->foreign(['organization_id', 'sale_id'], 'sale_fulfillments_sale_foreign')
                ->references(['organization_id', 'id'])
                ->on('sale_sales')
                ->restrictOnDelete();
        });

        DB::statement("ALTER TABLE sale_fulfillments ADD CONSTRAINT sale_fulfillments_status_check CHECK (status IN ('draft', 'ready', 'completed', 'cancelled'))");

        // quantities in the base unit of the sale line; no warehouse for an item that tracks no stock
        Schema::create('sale_fulfillment_lines', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')
                ->constrained('organization_organizations')
                ->restrictOnDelete();
            $table->uuid('fulfillment_id');
            $table->uuid('sale_line_id');
            $table->uuid('stock_location_id')->nullable();
            $table->bigInteger('quantity');
            $table->jsonb('stock_ids')->nullable();
            // minor units of the functional currency, once completed
            $table->bigInteger('total_cost')->nullable();
            // left the stock but never reached the customer, declared at completion
            $table->bigInteger('lost_quantity')->default(0);
            $table->bigInteger('lost_cost')->nullable();
            // what a `bill_and_hold` sale set aside again in the same warehouse for the goods lost
            $table->bigInteger('held_again_quantity')->nullable();
            $table->timestamps();

            $table->unique(['organization_id', 'id'], 'sale_fulfillment_lines_organization_id_id_unique');
            $table->index(['organization_id', 'fulfillment_id'], 'sale_fulfillment_lines_fulfillment_index');
            $table->index(['organization_id', 'sale_line_id'], 'sale_fulfillment_lines_sale_line_index');
            $table->index(['organization_id', 'stock_location_id'], 'sale_fulfillment_lines_stock_location_index');
            $table->foreign(['organization_id', 'fulfillment_id'], 'sale_fulfillment_lines_fulfillment_foreign')
                ->references(['organization_id', 'id'])
                ->on('sale_fulfillments')
                ->cascadeOnDelete();
            $table->foreign(['organization_id', 'sale_line_id'], 'sale_fulfillment_lines_sale_line_foreign')
                ->references(['organization_id', 'id'])
                ->on('sale_lines')
                ->restrictOnDelete();
            $table->foreign(['organization_id', 'stock_location_id'], 'sale_fulfillment_lines_stock_location_foreign')
                ->references(['organization_id', 'id'])
                ->on('catalog_stock_locations')
                ->restrictOnDelete();
        });

        DB::statement('ALTER TABLE sale_fulfillment_lines ADD CONSTRAINT sale_fulfillment_lines_quantity_check CHECK (quantity > 0 AND quantity <= 999999999999999999)');
        DB::statement('ALTER TABLE sale_fulfillment_lines ADD CONSTRAINT sale_fulfillment_lines_total_cost_check CHECK (total_cost IS NULL OR total_cost >= 0)');
        DB::statement('ALTER TABLE sale_fulfillment_lines ADD CONSTRAINT sale_fulfillment_lines_lost_check CHECK (lost_quantity >= 0 AND lost_quantity <= quantity AND (lost_cost IS NULL OR lost_cost >= 0) AND (held_again_quantity IS NULL OR (held_again_quantity >= 0 AND held_again_quantity <= lost_quantity)))');
        DB::statement('CREATE UNIQUE INDEX sale_fulfillment_lines_line_location_unique ON sale_fulfillment_lines (organization_id, fulfillment_id, sale_line_id, stock_location_id) NULLS NOT DISTINCT');

        // the lots the goods lost on the way came from, each with its exact share of the cost
        Schema::create('sale_fulfillment_line_losses', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')
                ->constrained('organization_organizations')
                ->restrictOnDelete();
            $table->uuid('fulfillment_line_id');
            // the inventory movement that took the lot out
            $table->uuid('out_movement_id');
            $table->bigInteger('quantity');
            $table->bigInteger('total_cost');
            $table->timestamps();

            $table->unique(['organization_id', 'fulfillment_line_id', 'out_movement_id'], 'sale_fulfillment_line_losses_movement_unique');
            $table->foreign(['organization_id', 'fulfillment_line_id'], 'sale_fulfillment_line_losses_line_foreign')
                ->references(['organization_id', 'id'])
                ->on('sale_fulfillment_lines')
                ->cascadeOnDelete();
        });

        DB::statement('ALTER TABLE sale_fulfillment_line_losses ADD CONSTRAINT sale_fulfillment_line_losses_quantity_check CHECK (quantity > 0 AND quantity <= 999999999999999999)');
        DB::statement('ALTER TABLE sale_fulfillment_line_losses ADD CONSTRAINT sale_fulfillment_line_losses_total_cost_check CHECK (total_cost >= 0)');
    }

    public function down(): void
    {
        Schema::dropIfExists('sale_fulfillment_line_losses');
        Schema::dropIfExists('sale_fulfillment_lines');
        Schema::dropIfExists('sale_fulfillments');

        Schema::table('sale_lines', function (Blueprint $table): void {
            $table->dropColumn('delivered_quantity');
        });

        Schema::table('sale_sales', function (Blueprint $table): void {
            $table->dropIndex('sale_sales_fully_delivered_created_at_index');
            $table->dropColumn('is_fully_delivered');
        });
    }
};
