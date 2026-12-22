<?php

declare(strict_types=1);

namespace Lahatre\ImportExport\Support;

use Illuminate\Support\Str;
use Lahatre\ImportExport\Data\ImportField;

/** Maps the columns of a file from their headers. */
final class MappingSuggestion
{
    /**
     * The free columns whose headers mean each field: first those to join, then its name, its label and its other aliases.
     *
     * @param  array<string, ImportField>  $fields
     * @param  list<array{position: int, name: string}>  $columns
     * @return array<string, array{columns: list<int>}>
     */
    public static function fromHeaders(array $fields, array $columns): array
    {
        $positions = [];

        foreach ($columns as $column) {
            $positions[CellConverter::word($column['name'])] ??= $column['position'];
        }

        unset($positions['']);
        $mapping = [];

        foreach ($fields as $name => $field) {
            foreach ([...array_filter($field->aliases, is_array(...)), $name, $field->label, ...array_filter($field->aliases, is_string(...))] as $headers) {
                $words = array_map(CellConverter::word(...), (array) $headers);

                if (array_all($words, fn (string $word): bool => isset($positions[$word]))) {
                    $mapping[$name] = ['columns' => array_map(fn (string $word): int => $positions[$word], $words)];
                    $positions = array_diff_key($positions, array_flip($words));

                    break;
                }
            }
        }

        return $mapping;
    }

    /**
     * The mapping of an earlier file moved to the columns of this one, found by their headers.
     *
     * @param  array<string, array{columns?: list<int>, value?: string, words?: array{yes: list<string>, no: list<string>}}>  $mapping
     * @param  list<array{position: int, name: string}>  $earlierColumns
     * @param  list<array{position: int, name: string}>  $columns
     * @return array<string, array{columns?: list<int>, value?: string, words?: array{yes: list<string>, no: list<string>}}>|null Null when a column it reads is missing.
     */
    public static function fromEarlier(array $mapping, array $earlierColumns, array $columns): ?array
    {
        $headers = array_flip(self::positionsByHeader($earlierColumns));
        $positions = self::positionsByHeader($columns);

        foreach ($mapping as $name => $source) {
            foreach ($source['columns'] ?? [] as $index => $position) {
                $header = $headers[$position] ?? null;

                if ($header === null || !isset($positions[$header])) {
                    return null;
                }

                $mapping[$name]['columns'][$index] = $positions[$header];
            }
        }

        return $mapping;
    }

    /**
     * @param  list<array{position: int, name: string}>  $columns
     * @return array<string, int> The second column of the same header is told apart by its rank.
     */
    private static function positionsByHeader(array $columns): array
    {
        $positions = [];
        $ranks = [];

        foreach ($columns as $column) {
            $header = Str::lower($column['name']);
            $ranks[$header] = ($ranks[$header] ?? 0) + 1;
            $positions["{$header}#{$ranks[$header]}"] = $column['position'];
        }

        return $positions;
    }
}
