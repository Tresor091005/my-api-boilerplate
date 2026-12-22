<?php

declare(strict_types=1);

namespace Lahatre\ImportExport\Services;

use Generator;
use Lahatre\ImportExport\Data\ExportColumn;
use Lahatre\ImportExport\Data\ImportDefinition;
use Lahatre\ImportExport\Data\LayoutData;
use Lahatre\ImportExport\Enums\Delimiter;
use Lahatre\ImportExport\Enums\FieldType;
use Lahatre\ImportExport\Models\Import;
use Lahatre\ImportExport\Models\Rejection;
use Lahatre\ImportExport\Support\CellConverter;
use Lahatre\ImportExport\Support\Staging;
use Lahatre\ImportExport\Support\TableWriter;

/** The rejected rows as the user wrote them, with their reasons in a last column: correct, then import again. */
final readonly class RejectionFileWriter
{
    private const int ROWS_READ_AT_ONCE = 1_000;

    public function __construct(private TableWriter $tableWriter) {}

    public function write(Import $import, ImportDefinition $definition, Staging $staging, string $directory, string $name): void
    {
        $this->tableWriter->write(
            $directory,
            $name,
            $import->format,
            LayoutData::fromArray($import->layout)->delimiter ?? Delimiter::Semicolon,
            [
                ...array_map(fn (array $column): ExportColumn => new ExportColumn("c{$column['position']}", $column['name']), $import->columns),
                new ExportColumn('reasons', __('import-export::messages.rejection_reasons')),
            ],
            $this->rows($import, $definition, $staging),
        );
    }

    /** @return Generator<int, list<string|null>> */
    private function rows(Import $import, ImportDefinition $definition, Staging $staging): Generator
    {
        $labels = $definition->labels();
        $converter = new CellConverter($import->format, $import->date_order, LayoutData::fromArray($import->layout)->countsDaysFrom1904);
        $width = count($import->columns);
        $dates = [];

        foreach ($import->mapping as $field => $source) {
            if (isset($source['columns']) && $definition->fields[$field]->type === FieldType::Date) {
                $dates[] = $source['columns'][0] - 1;
            }
        }

        $rejections = Rejection::query()
            ->where('organization_id', $import->organization_id)
            ->where('import_id', $import->id)
            ->orderBy('row_number')
            ->lazy(self::ROWS_READ_AT_ONCE)
            ->chunk(self::ROWS_READ_AT_ONCE);

        foreach ($rejections as $chunk) {
            $reasons = [];

            foreach ($chunk as $rejection) {
                $reasons[$rejection->row_number] = implode(' ', array_map(
                    fn (array $error): string => isset($labels[$error['field'] ?? '']) ? "[{$labels[$error['field']]}] {$error['message']}" : $error['message'],
                    $rejection->errors,
                ));
            }

            foreach ($staging->rows(array_keys($reasons)) as $number => $cells) {
                $cells = array_pad(array_slice($cells, 0, $width), $width, null);

                // Excel dates arrive as day numbers, which nobody could correct
                foreach ($dates as $index) {
                    $cells[$index] = $converter->date((string) $cells[$index]) ?? $cells[$index];
                }

                yield [...$cells, $reasons[$number]];
            }
        }
    }
}
