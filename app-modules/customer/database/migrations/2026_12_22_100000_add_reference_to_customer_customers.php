<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** The organization's own code for a customer: what an imported file knows them by. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('customer_customers', function (Blueprint $table): void {
            $table->string('reference', 50)->nullable()->after('organization_id');
        });

        DB::statement('CREATE UNIQUE INDEX customer_customers_reference_unique ON customer_customers (organization_id, lower(reference)) WHERE deleted_at IS NULL');
    }

    public function down(): void
    {
        DB::statement('DROP INDEX IF EXISTS customer_customers_reference_unique');

        Schema::table('customer_customers', function (Blueprint $table): void {
            $table->dropColumn('reference');
        });
    }
};
