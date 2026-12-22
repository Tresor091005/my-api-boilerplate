<?php

declare(strict_types=1);

namespace Lahatre\ImportExport\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Lahatre\ImportExport\Registries\DatasetRegistry;

final class ImportUploadRequest extends FormRequest
{
    /** @return array<string, ValidationRule|array<mixed>|string> */
    public function rules(DatasetRegistry $datasets): array
    {
        $maximumKilobytes = intdiv((int) config('import-export.limits.file_size'), 1024);

        return [
            'dataset' => ['required', 'string', Rule::in($datasets->importable())],
            'file'    => ['required', 'file', 'extensions:csv,tsv,txt,xlsx', "max:{$maximumKilobytes}"],
        ];
    }
}
