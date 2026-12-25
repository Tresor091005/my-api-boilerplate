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
        Schema::create('import_export_imports', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')
                ->constrained('organization_organizations')
                ->restrictOnDelete();
            $table->string('dataset', 50);
            $table->string('status', 30)->default('draft');
            $table->string('original_name');
            $table->string('format', 10);
            $table->unsignedBigInteger('size');
            // null once purged
            $table->text('file_path')->nullable();
            $table->jsonb('layout');
            $table->jsonb('sheets');
            $table->jsonb('columns');
            $table->jsonb('preview')->nullable();
            $table->jsonb('mapping')->nullable();
            // null once checked: every row creates a record
            $table->string('match_on', 50)->nullable();
            $table->string('mode', 30)->nullable();
            $table->string('date_order', 10)->nullable();
            // raised by each check, confirmation and resumption, so a job left from an earlier one stops
            $table->unsignedInteger('run')->default(0);
            $table->timestamp('run_at')->nullable();
            $table->foreignUuid('run_by')->nullable()->constrained('iam_member_roles')->nullOnDelete();
            // the last row of the file the current run settled
            $table->unsignedInteger('position')->default(0);
            $table->unsignedInteger('total_rows')->nullable();
            $table->unsignedInteger('created_count')->default(0);
            $table->unsignedInteger('updated_count')->default(0);
            $table->unsignedInteger('unchanged_count')->default(0);
            $table->unsignedInteger('skipped_count')->default(0);
            $table->unsignedInteger('rejected_count')->default(0);
            // of the last check, until its import starts
            $table->jsonb('result_preview')->nullable();
            $table->text('rejections_path')->nullable();
            $table->string('failure', 50)->nullable();
            $table->foreignUuid('created_by')->nullable()->constrained('iam_member_roles')->nullOnDelete();
            $table->timestamp('confirmed_at')->nullable();
            $table->foreignUuid('confirmed_by')->nullable()->constrained('iam_member_roles')->nullOnDelete();
            $table->timestamp('cancelled_at')->nullable();
            $table->foreignUuid('cancelled_by')->nullable()->constrained('iam_member_roles')->nullOnDelete();
            $table->timestamp('completed_at')->nullable();
            $table->timestamp('purged_at')->nullable();
            $table->timestamps();

            $table->unique(['organization_id', 'id'], 'import_export_imports_organization_id_id_unique');
            $table->index(['organization_id', 'created_at'], 'import_export_imports_created_at_index');
            $table->index('updated_at', 'import_export_imports_updated_at_index');
            $table->index('run_by', 'import_export_imports_run_by_index');
            $table->index('created_by', 'import_export_imports_created_by_index');
            $table->index('confirmed_by', 'import_export_imports_confirmed_by_index');
            $table->index('cancelled_by', 'import_export_imports_cancelled_by_index');
        });

        DB::statement("ALTER TABLE import_export_imports ADD CONSTRAINT import_export_imports_status_check CHECK (status IN ('draft', 'checking', 'checked', 'importing', 'completed', 'completed_with_errors', 'failed', 'cancelled'))");
        DB::statement("ALTER TABLE import_export_imports ADD CONSTRAINT import_export_imports_run_check CHECK (status IN ('draft', 'failed', 'cancelled') OR (mapping IS NOT NULL AND mode IS NOT NULL AND date_order IS NOT NULL))");

        Schema::create('import_export_rejections', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')
                ->constrained('organization_organizations')
                ->restrictOnDelete();
            $table->uuid('import_id');
            $table->unsignedInteger('row_number');
            $table->jsonb('errors');
            $table->timestamps();

            $table->unique(['organization_id', 'import_id', 'row_number'], 'import_export_rejections_row_unique');
            $table->foreign(['organization_id', 'import_id'], 'import_export_rejections_import_foreign')
                ->references(['organization_id', 'id'])
                ->on('import_export_imports')
                ->cascadeOnDelete();
        });

        // what the last check announced, until its import is over
        Schema::create('import_export_expected_writes', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')
                ->constrained('organization_organizations')
                ->restrictOnDelete();
            $table->uuid('import_id');
            $table->unsignedInteger('row_number');
            $table->jsonb('changes');
            $table->timestamps();

            $table->unique(['organization_id', 'import_id', 'row_number'], 'import_export_expected_writes_row_unique');
            $table->foreign(['organization_id', 'import_id'], 'import_export_expected_writes_import_foreign')
                ->references(['organization_id', 'id'])
                ->on('import_export_imports')
                ->cascadeOnDelete();
        });

        Schema::create('import_export_exports', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')
                ->constrained('organization_organizations')
                ->restrictOnDelete();
            $table->string('dataset', 50);
            $table->string('status', 30)->default('pending');
            $table->string('format', 10);
            $table->string('delimiter', 20)->nullable();
            $table->jsonb('columns');
            $table->jsonb('filters');
            $table->unsignedInteger('row_count')->nullable();
            $table->unsignedBigInteger('size')->nullable();
            // null until completed, and once purged
            $table->text('file_path')->nullable();
            $table->string('failure', 50)->nullable();
            $table->foreignUuid('created_by')->nullable()->constrained('iam_member_roles')->nullOnDelete();
            $table->timestamp('completed_at')->nullable();
            $table->timestamp('purged_at')->nullable();
            $table->timestamps();

            $table->unique(['organization_id', 'id'], 'import_export_exports_organization_id_id_unique');
            $table->index(['organization_id', 'created_at'], 'import_export_exports_created_at_index');
            $table->index('updated_at', 'import_export_exports_updated_at_index');
            $table->index('created_by', 'import_export_exports_created_by_index');
        });

        DB::statement("ALTER TABLE import_export_exports ADD CONSTRAINT import_export_exports_status_check CHECK (status IN ('pending', 'completed', 'failed'))");
    }

    public function down(): void
    {
        Schema::dropIfExists('import_export_exports');
        Schema::dropIfExists('import_export_expected_writes');
        Schema::dropIfExists('import_export_rejections');
        Schema::dropIfExists('import_export_imports');
    }
};
