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
        Schema::table('inventory_stocks', function (Blueprint $table): void {
            $table->bigInteger('blocked')->default(0)->after('remaining');
            $table->bigInteger('on_hand')->storedAs('remaining + blocked')->after('blocked');
        });

        DB::statement('ALTER TABLE inventory_stocks ADD CONSTRAINT inventory_stocks_blocked_check_non_negative CHECK (blocked >= 0)');
        DB::statement('ALTER TABLE inventory_stocks ADD CONSTRAINT inventory_stocks_on_hand_check_within_quantity CHECK (remaining + blocked <= quantity)');

        Schema::create('inventory_stock_blocks', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('organization_id');
            $table->uuid('stock_id');
            $table->string('reference_type');
            $table->uuid('reference_id');
            $table->bigInteger('quantity');
            $table->timestamps();

            $table->unique(['organization_id', 'stock_id', 'reference_type', 'reference_id'], 'inventory_stock_blocks_stock_reference_unique');
            $table->index(['organization_id', 'reference_type', 'reference_id'], 'inventory_stock_blocks_reference_index');
            $table->foreign(['organization_id', 'stock_id'], 'inventory_stock_blocks_organization_stock_fk')
                ->references(['organization_id', 'id'])
                ->on('inventory_stocks')
                ->restrictOnDelete();
        });

        DB::statement('ALTER TABLE inventory_stock_blocks ADD CONSTRAINT inventory_stock_blocks_quantity_check_positive CHECK (quantity > 0)');

        DB::statement('ALTER TABLE inventory_transactions DROP CONSTRAINT IF EXISTS inventory_transactions_transaction_type_check');
        DB::statement("ALTER TABLE inventory_transactions ADD CONSTRAINT inventory_transactions_transaction_type_check CHECK (transaction_type IN ('in', 'out', 'adjustment', 'transfer', 'block', 'release'))");

        DB::statement('ALTER TABLE inventory_movements DROP CONSTRAINT IF EXISTS inventory_movements_movement_type_check');
        DB::statement("ALTER TABLE inventory_movements ADD CONSTRAINT inventory_movements_movement_type_check CHECK (movement_type IN ('in', 'out', 'block', 'release'))");

        Schema::table('inventory_movements', function (Blueprint $table): void {
            $table->boolean('is_from_blocked')->default(false);
        });

        DB::statement("ALTER TABLE inventory_movements ADD CONSTRAINT inventory_movements_is_from_blocked_check CHECK (NOT is_from_blocked OR movement_type = 'out')");
    }

    public function down(): void
    {
        DB::table('inventory_movements')->whereIn('movement_type', ['block', 'release'])->delete();
        DB::table('inventory_transactions')->whereIn('transaction_type', ['block', 'release'])->whereNotNull('reversal_of_transaction_id')->delete();
        DB::table('inventory_transactions')->whereIn('transaction_type', ['block', 'release'])->delete();

        DB::statement('ALTER TABLE inventory_movements DROP CONSTRAINT IF EXISTS inventory_movements_is_from_blocked_check');
        Schema::table('inventory_movements', function (Blueprint $table): void {
            $table->dropColumn('is_from_blocked');
        });

        DB::statement('ALTER TABLE inventory_movements DROP CONSTRAINT IF EXISTS inventory_movements_movement_type_check');
        DB::statement("ALTER TABLE inventory_movements ADD CONSTRAINT inventory_movements_movement_type_check CHECK (movement_type IN ('in', 'out'))");

        DB::statement('ALTER TABLE inventory_transactions DROP CONSTRAINT IF EXISTS inventory_transactions_transaction_type_check');
        DB::statement("ALTER TABLE inventory_transactions ADD CONSTRAINT inventory_transactions_transaction_type_check CHECK (transaction_type IN ('in', 'out', 'adjustment', 'transfer'))");

        Schema::dropIfExists('inventory_stock_blocks');

        DB::statement('UPDATE inventory_stocks SET remaining = remaining + blocked WHERE blocked > 0');
        DB::statement('ALTER TABLE inventory_stocks DROP CONSTRAINT IF EXISTS inventory_stocks_on_hand_check_within_quantity');
        DB::statement('ALTER TABLE inventory_stocks DROP CONSTRAINT IF EXISTS inventory_stocks_blocked_check_non_negative');

        Schema::table('inventory_stocks', function (Blueprint $table): void {
            $table->dropColumn(['on_hand', 'blocked']);
        });
    }
};
