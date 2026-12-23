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
            // minor units: the whole lot at its entry, then what is still on hand
            $table->bigInteger('total_cost')->after('unit_cost');
            $table->bigInteger('on_hand_cost')->after('total_cost');
            $table->jsonb('cost_breakdown')->after('on_hand_cost');
        });

        Schema::table('inventory_movements', function (Blueprint $table): void {
            $table->bigInteger('total_cost')->default(0)->after('unit_cost');
            // the piece of the lot's breakdown an outgoing movement took
            $table->jsonb('cost_breakdown')->nullable()->after('total_cost');
        });

        DB::statement('UPDATE inventory_movements SET total_cost = quantity * unit_cost');
        DB::statement('ALTER TABLE inventory_stocks ADD CONSTRAINT inventory_stocks_on_hand_cost_check_within_total CHECK (on_hand_cost >= 0 AND on_hand_cost <= total_cost)');
        DB::statement('ALTER TABLE inventory_movements ADD CONSTRAINT inventory_movements_total_cost_check_non_negative CHECK (total_cost >= 0)');
        Schema::table('inventory_movements', function (Blueprint $table): void {
            $table->dropColumn('unit_cost');
        });
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE inventory_movements DROP CONSTRAINT inventory_movements_total_cost_check_non_negative');
        DB::statement('ALTER TABLE inventory_stocks DROP CONSTRAINT inventory_stocks_on_hand_cost_check_within_total');

        Schema::table('inventory_movements', function (Blueprint $table): void {
            $table->bigInteger('unit_cost')->default(0)->after('base_unit_code');
        });

        DB::statement('UPDATE inventory_movements SET unit_cost = total_cost / NULLIF(quantity, 0)');

        Schema::table('inventory_movements', function (Blueprint $table): void {
            $table->dropColumn(['total_cost', 'cost_breakdown']);
        });

        Schema::table('inventory_stocks', function (Blueprint $table): void {
            $table->dropColumn(['total_cost', 'on_hand_cost', 'cost_breakdown']);
        });
    }
};
