<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\ColumnDefinition;
use Illuminate\Support\Facades\Schema;
use Lahatre\Sentinel\Settings;

/**
 * Reads config/sentinel.php: set teams and key type before migrating.
 */
return new class extends Migration
{
    public function up(): void
    {
        $teams = Settings::teamsEnabled();
        $teamKey = Settings::teamKey();

        Schema::create(Settings::table('permissions'), function (Blueprint $table): void {
            $this->primaryKey($table);
            $table->string('name');
            $table->string('scope');
            $table->timestamps();

            $table->unique(['scope', 'name']);
        });

        Schema::create(Settings::table('roles'), function (Blueprint $table) use ($teams, $teamKey): void {
            $this->primaryKey($table);

            if ($teams) {
                $this->keyColumn($table, $teamKey)->nullable();
            }

            $table->string('name');
            $table->string('scope');
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            if (!$teams) {
                $table->unique(['scope', 'name']);
            }
        });

        if ($teams) {
            $this->uniqueRoleNamePerTeam($teamKey);
        }

        Schema::create(Settings::table('role_has_permissions'), function (Blueprint $table): void {
            $this->keyColumn($table, 'role_id');
            $this->keyColumn($table, 'permission_id');

            $table->foreign('role_id')->references('id')->on(Settings::table('roles'))->cascadeOnDelete();
            $table->foreign('permission_id')->references('id')->on(Settings::table('permissions'))->cascadeOnDelete();
            $table->primary(['role_id', 'permission_id']);
        });

        foreach ([['model_has_roles', 'role_id', 'roles'], ['model_has_permissions', 'permission_id', 'permissions']] as [$name, $pivotKey, $related]) {
            Schema::create(Settings::table($name), function (Blueprint $table) use ($teams, $teamKey, $pivotKey, $related): void {
                $this->keyColumn($table, $pivotKey);
                $table->string('model_type');
                $this->keyColumn($table, 'model_id');

                if ($teams) {
                    $this->keyColumn($table, $teamKey);
                }

                $table->timestamp('expires_at')->nullable();

                $table->foreign($pivotKey)->references('id')->on(Settings::table($related))->cascadeOnDelete();
                $table->unique($teams ? [$teamKey, $pivotKey, 'model_type', 'model_id'] : [$pivotKey, 'model_type', 'model_id'], "{$table->getTable()}_unique");
                $table->index($teams ? ['model_type', 'model_id', $teamKey] : ['model_type', 'model_id'], "{$table->getTable()}_subject_index");
            });
        }
    }

    public function down(): void
    {
        foreach (['model_has_permissions', 'model_has_roles', 'role_has_permissions', 'roles', 'permissions'] as $table) {
            Schema::dropIfExists(Settings::table($table));
        }
    }

    private function primaryKey(Blueprint $table): void
    {
        match (Settings::keyType()) {
            'int'  => $table->id(),
            'uuid' => $table->uuid('id')->primary(),
            'ulid' => $table->ulid('id')->primary(),
        };
    }

    private function keyColumn(Blueprint $table, string $column): ColumnDefinition
    {
        return match (Settings::keyType()) {
            'int'  => $table->unsignedBigInteger($column),
            'uuid' => $table->uuid($column),
            'ulid' => $table->ulid($column),
        };
    }

    /** Global roles (null team) must collide on name too, which a plain unique index does not do. */
    private function uniqueRoleNamePerTeam(string $teamKey): void
    {
        $connection = Schema::getConnection();
        $grammar = $connection->getQueryGrammar();
        $table = Settings::table('roles');
        $emptyKey = Settings::emptyTeamKey();

        $connection->statement(sprintf(
            'create unique index %s on %s (%s, (coalesce(%s, %s)), %s)',
            $grammar->wrap($connection->getTablePrefix().$table.'_scope_team_name_unique'),
            $grammar->wrapTable($table),
            $grammar->wrap('scope'),
            $grammar->wrap($teamKey),
            is_int($emptyKey) ? (string) $emptyKey : $connection->escape($emptyKey),
            $grammar->wrap('name'),
        ));
    }
};
