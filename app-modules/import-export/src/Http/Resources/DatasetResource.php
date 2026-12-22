<?php

declare(strict_types=1);

namespace Lahatre\ImportExport\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Lahatre\ImportExport\Data\ExportColumn;
use Lahatre\ImportExport\Data\ExportDefinition;
use Lahatre\ImportExport\Data\ImportDefinition;
use Lahatre\ImportExport\Data\ImportField;
use Lahatre\ImportExport\ViewData\Dataset;

/**
 * @property Dataset $resource
 */
class DatasetResource extends JsonResource
{
    /** @return array{key: string, label: string, import: array<string, mixed>|null, export: array<string, mixed>|null} */
    public function toArray(Request $request): array
    {
        return [
            'key'    => $this->resource->key,
            'label'  => $this->resource->import->label ?? $this->resource->export->label ?? $this->resource->key,
            'import' => $this->resource->import === null ? null : $this->import($this->resource->import),
            'export' => $this->resource->export === null ? null : $this->export($this->resource->export),
        ];
    }

    /** @return array<string, mixed> */
    private function import(ImportDefinition $definition): array
    {
        return [
            'modes'    => $this->resource->importModes,
            'match_on' => $definition->matchOn,
            'fields'   => array_values(array_map(fn (ImportField $field): array => [
                'name'               => $field->name,
                'label'              => $field->label,
                'type'               => $field->type,
                'required_to_create' => $field->requiredToCreate,
                'needs'              => $field->needs,
                'joins_columns'      => $field->type->joinsColumns(),
            ], $definition->fields)),
        ];
    }

    /** @return array<string, mixed> */
    private function export(ExportDefinition $definition): array
    {
        return [
            'columns' => array_values(array_map(fn (ExportColumn $column): array => [
                'name'  => $column->name,
                'label' => $column->label,
                'type'  => $column->type,
            ], $definition->columns)),
        ];
    }
}
