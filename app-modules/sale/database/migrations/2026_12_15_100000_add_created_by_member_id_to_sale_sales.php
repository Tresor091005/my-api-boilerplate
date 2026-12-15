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
        Schema::table('sale_sales', function (Blueprint $table): void {
            $table->foreignUuid('created_by_member_id')
                ->nullable()
                ->after('cancelled_at')
                ->constrained('iam_organization_members')
                ->nullOnDelete();
            $table->index('created_by_member_id', 'sale_sales_created_by_member_id_index');
        });

        DB::statement(<<<'SQL'
            UPDATE sale_sales
            SET created_by_member_id = sale_transitions.member_id
            FROM sale_transitions
            WHERE sale_transitions.organization_id = sale_sales.organization_id
              AND sale_transitions.sale_id = sale_sales.id
              AND sale_transitions.event = 'create'
            SQL);
    }

    public function down(): void
    {
        Schema::table('sale_sales', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('created_by_member_id');
        });
    }
};
