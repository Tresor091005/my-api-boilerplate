<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

it('forbids ambiguous unit_code columns', function (): void {
    $failures = [];

    foreach (Schema::getTables() as $table) {
        $tableName = $table['name'];

        if (Schema::hasColumn($tableName, 'unit_code')) {
            $failures[] = "Table [{$tableName}] has a forbidden [unit_code] column. Use [base_unit_code] or [display_unit_code].";
        }
    }

    if ($failures !== []) {
        $this->fail("Ambiguous Unit Code Columns:\n\n".implode("\n", $failures));
    }

    expect(true)->toBeTrue();
});

it('points every gesture author column at the member role, beside its date', function (): void {
    $failures = [];

    foreach (Schema::getTables() as $table) {
        $tableName = $table['name'];
        $columns = Schema::getColumnListing($tableName);

        foreach (array_filter($columns, fn (string $column): bool => str_ends_with($column, '_by')) as $column) {
            $target = DB::selectOne("
                SELECT ccu.table_name
                FROM information_schema.table_constraints AS tc
                JOIN information_schema.key_column_usage AS kcu
                  ON tc.constraint_name = kcu.constraint_name AND tc.table_schema = kcu.table_schema
                JOIN information_schema.constraint_column_usage AS ccu
                  ON tc.constraint_name = ccu.constraint_name AND tc.table_schema = ccu.table_schema
                WHERE tc.constraint_type = 'FOREIGN KEY' AND tc.table_name = ? AND kcu.column_name = ?
            ", [$tableName, $column]);

            if ($target?->table_name !== 'iam_member_roles') {
                $failures[] = "{$tableName}.{$column} must reference iam_member_roles";
            }

            if (!in_array(Str::beforeLast($column, '_by').'_at', $columns, true)) {
                $failures[] = "{$tableName}.{$column} has no ".Str::beforeLast($column, '_by').'_at';
            }
        }
    }

    expect($failures)->toBe([]);
});

it('ensures all foreign keys are indexed', function (): void {
    $tables = Schema::getTables();
    $ignoredTables = config('model-integrity.ignored_tables', []);

    $failures = [];

    foreach ($tables as $table) {
        $tableName = $table['name'];
        if (in_array($tableName, $ignoredTables, true)) {
            continue;
        }

        // Fetch actual foreign keys from Postgres
        $foreignKeys = DB::select("
            SELECT kcu.column_name
                , tc.constraint_name
                , kcu.ordinal_position
            FROM information_schema.table_constraints AS tc
            JOIN information_schema.key_column_usage AS kcu
              ON tc.constraint_name = kcu.constraint_name
              AND tc.table_schema = kcu.table_schema
            WHERE tc.constraint_type = 'FOREIGN KEY'
              AND tc.table_name = ?
            ORDER BY tc.constraint_name, kcu.ordinal_position
        ", [$tableName]);

        $indexes = Schema::getIndexes($tableName);

        $foreignKeyColumns = collect($foreignKeys)
            ->groupBy('constraint_name')
            ->map(fn ($columns): array => $columns
                ->sortBy('ordinal_position')
                ->pluck('column_name')
                ->values()
                ->all());

        foreach ($foreignKeyColumns as $columns) {
            $hasCompositeSupportingIndex = collect($indexes)->contains(
                fn (array $index): bool => array_slice($index['columns'], 0, count($columns)) === $columns
            );
            $hasColumnSupportingIndexes = collect($columns)->every(
                fn (string $column): bool => collect($indexes)->contains(
                    fn (array $index): bool => ($index['columns'][0] ?? null) === $column
                )
            );

            if (!$hasCompositeSupportingIndex && !$hasColumnSupportingIndexes) {
                $failures[] = "Table [{$tableName}]: Foreign key columns [".implode(', ', $columns).'] have no supporting index prefix.';
            }
        }
    }

    if ($failures !== []) {
        $this->fail("Missing Database Indexes for Foreign Keys:\n\n".implode("\n", $failures));
    }

    expect(true)->toBeTrue();
});

it('ensures indexes on soft-deletable tables have whereNull deleted_at', function (): void {
    $tables = Schema::getTables();
    $ignoredTables = config('model-integrity.ignored_tables', []);
    $ignoredColumnsMap = config('model-integrity.ignored_soft_delete_partial_columns', []);
    $ignoredIndexesMap = config('model-integrity.ignored_soft_delete_partial_indexes', []);

    $failures = [];

    foreach ($tables as $table) {
        $tableName = $table['name'];
        if (in_array($tableName, $ignoredTables, true)) {
            continue;
        }

        $columns = Schema::getColumnListing($tableName);
        if (!in_array('deleted_at', $columns, true)) {
            continue;
        }

        $indexes = Schema::getIndexes($tableName);
        $ignoredColumns = $ignoredColumnsMap[$tableName] ?? [];
        $ignoredIndexes = $ignoredIndexesMap[$tableName] ?? [];

        foreach ($indexes as $index) {
            // Skip primary keys
            if ($index['primary']) {
                continue;
            }

            if (in_array($index['name'], $ignoredIndexes, true)) {
                continue;
            }

            // The single-column deleted_at index is intentionally global.
            if ($index['columns'] === ['deleted_at']) {
                continue;
            }

            // Check if ANY column in the index is explicitly ignored
            $hasIgnoredColumn = array_intersect($index['columns'], $ignoredColumns) !== [];
            if ($hasIgnoredColumn) {
                continue;
            }

            // Fetch the raw index definition from Postgres to check the WHERE clause
            $indexName = $index['name'];
            $definition = DB::selectOne('SELECT indexdef FROM pg_indexes WHERE tablename = ? AND indexname = ?', [$tableName, $indexName]);

            if ($definition && !Str::contains($definition->indexdef, 'deleted_at IS NULL')) {
                $failures[] = "Table [{$tableName}]: Index [{$indexName}] on columns [".implode(', ', $index['columns'])."] is missing 'WHERE deleted_at IS NULL'.";
            }
        }
    }

    if ($failures !== []) {
        $this->fail("Soft Delete Index Failures (Indexes on SoftDelete tables should be partial):\n\n".implode("\n", $failures));
    }

    expect(true)->toBeTrue();
});

it('ensures soft-deletable tables are indexed for deleted_at filtering', function (): void {
    $tables = Schema::getTables();
    $ignoredTables = config('model-integrity.ignored_tables', []);

    $failures = [];

    foreach ($tables as $table) {
        $tableName = $table['name'];
        if (in_array($tableName, $ignoredTables, true)) {
            continue;
        }

        $columns = Schema::getColumnListing($tableName);
        if (!in_array('deleted_at', $columns, true)) {
            continue;
        }

        $indexes = Schema::getIndexes($tableName);
        $hasDeletedAtColumnIndex = collect($indexes)->contains(
            fn (array $index): bool => in_array('deleted_at', $index['columns'], true)
        );

        $hasPartialDeletedAtPredicate = collect($indexes)->contains(function (array $index) use ($tableName): bool {
            if ($index['primary']) {
                return false;
            }

            $definition = DB::selectOne('SELECT indexdef FROM pg_indexes WHERE tablename = ? AND indexname = ?', [$tableName, $index['name']]);

            return $definition !== null && Str::contains($definition->indexdef, 'deleted_at IS NULL');
        });

        if (!$hasDeletedAtColumnIndex && !$hasPartialDeletedAtPredicate) {
            $failures[] = "Table [{$tableName}] has soft deletes but neither a deleted_at index nor a partial index with 'WHERE deleted_at IS NULL'.";
        }
    }

    if ($failures !== []) {
        $this->fail("Missing deleted_at filtering indexes on soft-deletable tables:\n\n".implode("\n", $failures));
    }

    expect(true)->toBeTrue();
});

it('ensures all primary keys are named id and use UUIDs', function (): void {
    $tables = Schema::getTables();
    $ignoredTables = array_merge(
        config('model-integrity.ignored_tables', []),
        config('model-integrity.composite_pkey', []),
    );

    $failures = [];

    foreach ($tables as $table) {
        $tableName = $table['name'];
        if (in_array($tableName, $ignoredTables, true)) {
            continue;
        }

        $indexes = Schema::getIndexes($tableName);
        $primaryKey = collect($indexes)->firstWhere('primary', true);

        if (!$primaryKey) {
            $failures[] = "Table [{$tableName}]: Missing primary key.";
            continue;
        }

        if (count($primaryKey['columns']) > 1) {
            $failures[] = "Table [{$tableName}]: Composite primary key detected [".implode(', ', $primaryKey['columns'])."]. Expected a single 'id' column.";
            continue;
        }

        $pkColumn = $primaryKey['columns'][0];
        if ($pkColumn !== 'id') {
            $failures[] = "Table [{$tableName}]: Primary key is named [{$pkColumn}]. Expected 'id'.";
        }

        // Check type via Postgres information_schema
        $columnInfo = DB::selectOne('
            SELECT data_type, udt_name
            FROM information_schema.columns
            WHERE table_name = ? AND column_name = ?
        ', [$tableName, $pkColumn]);

        if ($columnInfo && $columnInfo->udt_name !== 'uuid') {
            $failures[] = "Table [{$tableName}]: Primary key [{$pkColumn}] is of type [{$columnInfo->udt_name}]. Expected 'uuid'.";
        }
    }

    if ($failures !== []) {
        $this->fail("Primary Key Integrity Failures:\n\n".implode("\n", $failures));
    }

    expect(true)->toBeTrue();
});

it('ensures all JSON columns use jsonb for better performance', function (): void {
    $tables = Schema::getTables();
    $ignoredTables = config('model-integrity.ignored_tables', []);

    $failures = [];

    foreach ($tables as $table) {
        $tableName = $table['name'];
        if (in_array($tableName, $ignoredTables, true)) {
            continue;
        }

        $jsonColumns = DB::select("
            SELECT column_name, data_type
            FROM information_schema.columns
            WHERE table_name = ? AND data_type = 'json'
        ", [$tableName]);

        foreach ($jsonColumns as $column) {
            $failures[] = "Table [{$tableName}]: Column [{$column->column_name}] uses 'json' type. Use 'jsonb' instead for indexing and performance.";
        }
    }

    if ($failures !== []) {
        $this->fail("JSON Type Integrity Failures:\n\n".implode("\n", $failures));
    }

    expect(true)->toBeTrue();
});

it('ensures persisted quantity columns use bigint', function (): void {
    $ignoredTables = config('model-integrity.ignored_tables', []);
    $exceptions = config('model-integrity.quantity_bigint_exceptions', []);
    $failures = [];

    $quantityColumns = DB::select('
        SELECT table_name, udt_name
        FROM information_schema.columns
        WHERE table_schema = current_schema()
          AND column_name = \'quantity\'
    ');

    foreach ($quantityColumns as $column) {
        if (in_array($column->table_name, $ignoredTables, true)
            || in_array($column->table_name, $exceptions, true)
        ) {
            continue;
        }

        if ($column->udt_name !== 'int8') {
            $failures[] = "Table [{$column->table_name}]: Column [quantity] uses [{$column->udt_name}]. Expected PostgreSQL [bigint].";
        }
    }

    if ($failures !== []) {
        $this->fail("Quantity Type Integrity Failures:\n\n".implode("\n", $failures));
    }

    expect(true)->toBeTrue();
});

it('ensures boolean columns follow naming conventions', function (): void {
    $tables = Schema::getTables();
    $ignoredTables = config('model-integrity.ignored_tables', []);
    $allowedPrefixes = ['is_', 'has_', 'can_', 'should_'];
    $allowedSemanticNames = ['stock_tracking_enabled'];

    $failures = [];

    foreach ($tables as $table) {
        $tableName = $table['name'];
        if (in_array($tableName, $ignoredTables, true)) {
            continue;
        }

        $boolColumns = DB::select("
            SELECT column_name
            FROM information_schema.columns
            WHERE table_name = ? AND data_type = 'boolean'
        ", [$tableName]);

        foreach ($boolColumns as $column) {
            $name = $column->column_name;
            $hasValidPrefix = in_array($name, $allowedSemanticNames, true)
                || array_any($allowedPrefixes, fn (string $prefix): bool => str_starts_with((string) $name, (string) $prefix));

            if (!$hasValidPrefix) {
                $failures[] = "Table [{$tableName}]: Boolean column [{$name}] does not follow naming convention. Expected prefix: ".implode(', ', $allowedPrefixes).' or an approved semantic name.';
            }
        }
    }

    if ($failures !== []) {
        $this->fail("Boolean Naming Convention Failures:\n\n".implode("\n", $failures));
    }

    expect(true)->toBeTrue();
});

it('ensures all business tables have a multi-tenancy column (organization_id or tenant_id)', function (): void {
    $tables = Schema::getTables();
    $ignoredTables = array_merge(
        config('model-integrity.ignored_tables', []),
        config('model-integrity.tenancy_ignored_tables', []),
    );

    $failures = [];

    foreach ($tables as $table) {
        $tableName = $table['name'];
        if (in_array($tableName, $ignoredTables, true)) {
            continue;
        }

        $hasOrgId = Schema::hasColumn($tableName, 'organization_id');
        $hasTenantId = Schema::hasColumn($tableName, 'tenant_id');

        if (!$hasOrgId && !$hasTenantId) {
            $failures[] = "Table [{$tableName}] is missing a multi-tenancy column ('organization_id' or 'tenant_id').";
        }
    }

    if ($failures !== []) {
        $this->fail("Multi-tenancy Integrity Failures:\n\n".implode("\n", $failures));
    }

    expect(true)->toBeTrue();
});

it('ensures all unique indexes in business tables include multi-tenancy columns', function (): void {
    $tables = Schema::getTables();
    $ignoredTables = config('model-integrity.ignored_tables', []);
    $exemptions = config('model-integrity.exempt_global_uniqueness', []);

    $failures = [];

    foreach ($tables as $table) {
        $tableName = $table['name'];
        if (in_array($tableName, $ignoredTables, true)) {
            continue;
        }

        $tenancyColumn = null;
        if (Schema::hasColumn($tableName, 'organization_id')) {
            $tenancyColumn = 'organization_id';
        } elseif (Schema::hasColumn($tableName, 'tenant_id')) {
            $tenancyColumn = 'tenant_id';
        }

        if (!$tenancyColumn) {
            continue;
        }

        $indexes = Schema::getIndexes($tableName);
        $tableExemptions = $exemptions[$tableName] ?? [];

        foreach ($indexes as $index) {
            // Skip primary keys
            if ($index['primary']) {
                continue;
            }

            // Only check unique indexes
            if (!$index['unique']) {
                continue;
            }

            // Skip if explicitly exempt
            if (in_array($index['name'], $tableExemptions, true)) {
                continue;
            }

            // Check if tenancy column is in the columns
            if (!in_array($tenancyColumn, $index['columns'], true)) {
                $failures[] = "Table [{$tableName}]: Unique index [{$index['name']}] on columns [".implode(', ', $index['columns'])."] is missing '{$tenancyColumn}'.";
            }
        }
    }

    if ($failures !== []) {
        $this->fail("Unique Index Multi-tenancy Failures:\n\n".implode("\n", $failures));
    }

    expect(true)->toBeTrue();
});

it('ensures polymorphic column pairs are covered by a composite index', function (): void {
    $tables = Schema::getTables();
    $ignoredTables = config('model-integrity.ignored_tables', []);
    $failures = [];

    foreach ($tables as $table) {
        $tableName = $table['name'];
        if (in_array($tableName, $ignoredTables, true)) {
            continue;
        }

        $columns = Schema::getColumnListing($tableName);
        $typeColumns = array_filter(
            $columns,
            fn (string $column): bool => str_ends_with($column, '_type')
                && in_array(Str::beforeLast($column, '_type').'_id', $columns, true),
        );
        $indexes = Schema::getIndexes($tableName);

        foreach ($typeColumns as $typeColumn) {
            $idColumn = Str::beforeLast($typeColumn, '_type').'_id';
            $hasCompositeIndex = collect($indexes)->contains(function (array $index) use ($idColumn, $typeColumn): bool {
                $indexedColumns = array_values($index['columns']);

                foreach ($indexedColumns as $position => $indexedColumn) {
                    $nextColumn = $indexedColumns[$position + 1] ?? null;

                    if (($indexedColumn === $typeColumn && $nextColumn === $idColumn)
                        || ($indexedColumn === $idColumn && $nextColumn === $typeColumn)) {
                        return true;
                    }
                }

                return false;
            });

            if (!$hasCompositeIndex) {
                $failures[] = "Table [{$tableName}]: Polymorphic pair [{$typeColumn}, {$idColumn}] is not adjacent in a composite index.";
            }
        }
    }

    if ($failures !== []) {
        $this->fail("Polymorphic Index Failures:\n\n".implode("\n", $failures));
    }

    expect(true)->toBeTrue();
});
