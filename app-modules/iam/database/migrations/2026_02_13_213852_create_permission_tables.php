<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Published from lahatre/sentinel (create_sentinel_tables) for config/sentinel.php: teams on team_id, uuid keys,
 * soft-deleted roles. Roles also carry a description.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('iam_permissions', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('name');
            $table->string('scope');
            $table->timestamps();

            $table->unique(['scope', 'name'], 'iam_permissions_scope_name_unique');
        });

        Schema::create('iam_roles', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('team_id')->nullable();
            $table->string('name');
            $table->string('scope');
            $table->string('description')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->softDeletes();
        });

        DB::statement(
            'CREATE UNIQUE INDEX iam_roles_scope_team_name_unique '
            ."ON iam_roles (scope, (COALESCE(team_id, '00000000-0000-0000-0000-000000000000')), name) "
            .'WHERE deleted_at IS NULL'
        );
        DB::statement('CREATE INDEX iam_roles_team_id_index ON iam_roles (team_id) WHERE deleted_at IS NULL');

        Schema::create('iam_role_has_permissions', function (Blueprint $table): void {
            $table->uuid('role_id');
            $table->uuid('permission_id');

            $table->foreign('role_id')->references('id')->on('iam_roles')->cascadeOnDelete();
            $table->foreign('permission_id')->references('id')->on('iam_permissions')->cascadeOnDelete();
            $table->primary(['role_id', 'permission_id']);
            $table->index('permission_id');
        });

        foreach (['iam_model_has_roles' => ['role_id', 'iam_roles'], 'iam_model_has_permissions' => ['permission_id', 'iam_permissions']] as $tableName => [$pivotKey, $related]) {
            Schema::create($tableName, function (Blueprint $table) use ($tableName, $pivotKey, $related): void {
                $table->uuid($pivotKey);
                $table->string('model_type');
                $table->uuid('model_id');
                $table->uuid('team_id');
                $table->timestamp('expires_at')->nullable();

                $table->foreign($pivotKey)->references('id')->on($related)->cascadeOnDelete();
                $table->unique(['team_id', $pivotKey, 'model_type', 'model_id'], "{$tableName}_unique");
                $table->index(['model_type', 'model_id', 'team_id'], "{$tableName}_subject_index");
                $table->index($pivotKey);
            });
        }
    }

    public function down(): void
    {
        foreach (['iam_model_has_permissions', 'iam_model_has_roles', 'iam_role_has_permissions', 'iam_roles', 'iam_permissions'] as $tableName) {
            Schema::dropIfExists($tableName);
        }
    }
};
