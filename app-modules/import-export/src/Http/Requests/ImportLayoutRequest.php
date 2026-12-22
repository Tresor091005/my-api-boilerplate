<?php

declare(strict_types=1);

namespace Lahatre\ImportExport\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Lahatre\ImportExport\Enums\Delimiter;
use Lahatre\ImportExport\Models\Import;
use Lahatre\ImportExport\Services\FileInspector;

/** What is left out is found again by the inspection. */
final class ImportLayoutRequest extends FormRequest
{
    /** @return array<string, ValidationRule|array<mixed>|string> */
    public function rules(): array
    {
        /** @var Import $import */
        $import = $this->route('import');

        return [
            'sheet'      => ['nullable', 'string', Rule::in($import->sheets)],
            'header_row' => ['nullable', 'integer', 'min:1', 'max:'.FileInspector::LAST_HEADER_ROW],
            'delimiter'  => ['nullable', Rule::enum(Delimiter::class)],
        ];
    }
}
