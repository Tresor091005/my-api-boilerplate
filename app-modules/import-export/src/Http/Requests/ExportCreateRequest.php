<?php

declare(strict_types=1);

namespace Lahatre\ImportExport\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Lahatre\ImportExport\Enums\Delimiter;
use Lahatre\ImportExport\Enums\FileFormat;
use Lahatre\ImportExport\Registries\DatasetRegistry;

final class ExportCreateRequest extends FormRequest
{
    /** @return array<string, ValidationRule|array<mixed>|string> */
    public function rules(DatasetRegistry $datasets): array
    {
        $dataset = $this->input('dataset');
        $exporter = in_array($dataset, $datasets->exportable(), true) ? $datasets->exporter($dataset) : null;
        $filterRules = $exporter?->filterRules() ?? [];
        $rules = [
            'dataset'   => ['required', 'string', Rule::in($datasets->exportable())],
            'format'    => ['required', Rule::enum(FileFormat::class)],
            'delimiter' => ['nullable', Rule::enum(Delimiter::class)],
            'columns'   => ['nullable', 'array', 'list', 'min:1'],
            'columns.*' => ['string', 'distinct', Rule::in(array_keys($exporter?->definition()->columns ?? []))],
            'filters'   => ['nullable', 'array:'.implode(',', array_keys($filterRules))],
        ];

        foreach ($filterRules as $filter => $filterRule) {
            $rules["filters.{$filter}"] = $filterRule;
        }

        return $rules;
    }
}
