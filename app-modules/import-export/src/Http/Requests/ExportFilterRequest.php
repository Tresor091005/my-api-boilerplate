<?php

declare(strict_types=1);

namespace Lahatre\ImportExport\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Lahatre\ImportExport\Enums\ExportStatus;

final class ExportFilterRequest extends FormRequest
{
    /** @return array<string, ValidationRule|array<mixed>|string> */
    public function rules(): array
    {
        return [
            'per_page'   => ['integer', 'min:1', 'max:100'],
            'cursor'     => ['nullable', 'string'],
            'sort_order' => ['string', Rule::in(['asc', 'desc'])],
            'dataset'    => ['nullable', 'string', 'max:50'],
            'status'     => ['nullable', Rule::enum(ExportStatus::class)],
        ];
    }
}
