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
        Schema::table('sale_lines', function (Blueprint $table): void {
            $table->unique(['organization_id', 'id'], 'sale_lines_organization_id_id_unique');
        });

        // quantities in the base unit of the line, like `sale_lines.quantity`
        Schema::create('sale_line_sources', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')
                ->constrained('organization_organizations')
                ->restrictOnDelete();
            $table->uuid('sale_line_id');
            $table->uuid('stock_location_id');
            $table->bigInteger('quantity');
            $table->bigInteger('delivered_quantity')->default(0);
            $table->jsonb('stock_ids')->nullable();
            $table->timestamps();

            $table->unique(['organization_id', 'sale_line_id', 'stock_location_id'], 'sale_line_sources_line_location_unique');
            $table->index(['organization_id', 'stock_location_id'], 'sale_line_sources_stock_location_index');
            $table->foreign(['organization_id', 'sale_line_id'], 'sale_line_sources_line_foreign')
                ->references(['organization_id', 'id'])
                ->on('sale_lines')
                ->cascadeOnDelete();
            $table->foreign(['organization_id', 'stock_location_id'], 'sale_line_sources_stock_location_foreign')
                ->references(['organization_id', 'id'])
                ->on('catalog_stock_locations')
                ->restrictOnDelete();
        });

        DB::statement('ALTER TABLE sale_line_sources ADD CONSTRAINT sale_line_sources_quantity_check CHECK (quantity > 0 AND quantity <= 999999999999999999)');
        DB::statement('ALTER TABLE sale_line_sources ADD CONSTRAINT sale_line_sources_delivered_quantity_check CHECK (delivered_quantity >= 0 AND delivered_quantity <= quantity)');

        Schema::create('sale_line_preferred_sources', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')
                ->constrained('organization_organizations')
                ->restrictOnDelete();
            $table->uuid('sale_line_id');
            $table->uuid('stock_location_id');
            $table->bigInteger('quantity');
            $table->jsonb('stock_ids')->nullable();
            $table->timestamps();

            $table->unique(['organization_id', 'sale_line_id', 'stock_location_id'], 'sale_line_preferred_sources_line_location_unique');
            $table->index(['organization_id', 'stock_location_id'], 'sale_line_preferred_sources_stock_location_index');
            $table->foreign(['organization_id', 'sale_line_id'], 'sale_line_preferred_sources_line_foreign')
                ->references(['organization_id', 'id'])
                ->on('sale_lines')
                ->cascadeOnDelete();
            $table->foreign(['organization_id', 'stock_location_id'], 'sale_line_preferred_sources_stock_location_foreign')
                ->references(['organization_id', 'id'])
                ->on('catalog_stock_locations')
                ->restrictOnDelete();
        });

        DB::statement('ALTER TABLE sale_line_preferred_sources ADD CONSTRAINT sale_line_preferred_sources_quantity_check CHECK (quantity > 0 AND quantity <= 999999999999999999)');
    }

    public function down(): void
    {
        Schema::dropIfExists('sale_line_preferred_sources');
        Schema::dropIfExists('sale_line_sources');

        Schema::table('sale_lines', function (Blueprint $table): void {
            $table->dropUnique('sale_lines_organization_id_id_unique');
        });
    }
};
