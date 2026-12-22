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
        // the last time someone completed or corrected the expiration of the lot, and who
        Schema::table('inventory_stocks', function (Blueprint $table): void {
            $table->timestamp('expiration_changed_at')->nullable();
            $table->foreignUuid('expiration_changed_by')
                ->nullable()
                ->constrained('iam_member_roles')
                ->nullOnDelete();
        });

        DB::statement('CREATE INDEX inventory_stocks_expiration_changed_by_index ON inventory_stocks (expiration_changed_by) WHERE deleted_at IS NULL');
    }

    public function down(): void
    {
        Schema::table('inventory_stocks', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('expiration_changed_by');
            $table->dropColumn('expiration_changed_at');
        });
    }
};
