<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // the member role that created the draft; only its member replaces it
        Schema::table('sale_sales', function (Blueprint $table): void {
            $table->foreignUuid('created_by')
                ->nullable()
                ->after('cancelled_at')
                ->constrained('iam_member_roles')
                ->nullOnDelete();
            $table->index('created_by', 'sale_sales_created_by_index');
        });
    }

    public function down(): void
    {
        Schema::table('sale_sales', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('created_by');
        });
    }
};
