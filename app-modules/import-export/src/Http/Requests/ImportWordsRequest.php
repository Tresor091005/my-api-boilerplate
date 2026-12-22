<?php

declare(strict_types=1);

namespace Lahatre\ImportExport\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Lahatre\ImportExport\Data\ImportField;
use Lahatre\ImportExport\Enums\FieldType;
use Lahatre\ImportExport\Models\Import;
use Lahatre\ImportExport\Registries\DatasetRegistry;

final class ImportWordsRequest extends FormRequest
{
    /** @return array<string, ValidationRule|array<mixed>|string> */
    public function rules(DatasetRegistry $datasets): array
    {
        /** @var Import $import */
        $import = $this->route('import');
        $fields = array_filter(
            $datasets->importer($import->dataset)->definition()->fields,
            fn (ImportField $field): bool => $field->type === FieldType::Boolean,
        );

        return [
            'field'  => ['required', 'string', Rule::in(array_keys($fields))],
            'column' => ['required', 'integer', Rule::in(array_column($import->columns, 'position'))],
        ];
    }
}
