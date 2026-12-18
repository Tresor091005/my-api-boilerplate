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
            $this->softDeletesIfUsed($table, 'permissions');
        });

        $this->uniqueIndex('permissions', ['scope', 'name']);

        Schema::create(Settings::table('roles'), function (Blueprint $table) use ($teams, $teamKey): void {
            $this->primaryKey($table);

            if ($teams) {
                $this->keyColumn($table, $teamKey)->nullable();
            }

            $table->string('name');
            $table->string('scope');
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $this->softDeletesIfUsed($table, 'roles');
        });

        $this->uniqueIndex('roles', $teams ? ['scope', [$teamKey, Settings::emptyTeamKey()], 'name'] : ['scope', 'name'], $teams ? 'scope_team_name_unique' : 'scope_name_unique');

        Schema::create(Settings::table('role_has_permissions'), function (Blueprint $table): void {
            $this->keyColumn($table, 'role_id');
            $this->keyColumn($table, 'permission_id');

            $table->foreign('role_id')->references('id')->on(Settings::table('roles'))->cascadeOnDelete();
            $table->foreign('permission_id')->references('id')->on(Settings::table('permissions'))->cascadeOnDelete();
            $table->primary(['role_id', 'permission_id']);
            $table->index('permission_id', "{$table->getTable()}_permission_id_index");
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
                $table->index($pivotKey, "{$table->getTable()}_{$pivotKey}_index");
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

    /** @param 'roles'|'permissions' $tableName */
    private function softDeletesIfUsed(Blueprint $table, string $tableName): void
    {
        $column = Settings::deletedAtColumn($tableName);

        if ($column !== null) {
            $table->softDeletes($column);
        }
    }

    /**
     * A unique index. A nullable column given as [column, empty value] is compared through COALESCE, so that
     * two rows with null collide (global roles). Soft-deleted rows are left out so a deleted name can be taken
     * again: a partial index on PostgreSQL and SQLite, and on MySQL, which has none, deleted_at compared
     * through COALESCE too.
     *
     * @param  'roles'|'permissions'  $table
     * @param  list<string|array{0: string, 1: int|string}>  $columns
     */
    private function uniqueIndex(string $table, array $columns, string $suffix = 'scope_name_unique'): void
    {
        $connection = Schema::getConnection();
        $grammar = $connection->getQueryGrammar();
        $deletedAt = Settings::deletedAtColumn($table);
        $where = '';

        if ($deletedAt !== null && $connection->getDriverName() === 'mysql') {
            $columns[] = [$deletedAt, '1970-01-01 00:00:00'];
        } elseif ($deletedAt !== null) {
            $where = ' where '.$grammar->wrap($deletedAt).' is null';
        }

        $name = Settings::table($table);

        $parts = array_map(fn (string|array $column): string => is_string($column)
            ? $grammar->wrap($column)
            : sprintf('(coalesce(%s, %s))', $grammar->wrap($column[0]), is_int($column[1]) ? (string) $column[1] : $connection->escape($column[1])), $columns);

        $connection->statement(sprintf(
            'create unique index %s on %s (%s)%s',
            $grammar->wrap($connection->getTablePrefix().$name.'_'.$suffix),
            $grammar->wrapTable($name),
            implode(', ', $parts),
            $where,
        ));
    }
};
