<?php

declare(strict_types=1);

namespace Lahatre\Sale\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;
use Lahatre\Sale\Http\Requests\Concerns\ValidatesLineSources;
use Lahatre\Sale\Models\Sale;
use Lahatre\Shared\Rules\BulkExists;

/** Each line sent gets its sources replaced whole; an empty list suits a line whose item tracks no stock. */
final class SaleSourcesRequest extends FormRequest
{
    use ValidatesLineSources;

    /** @return array<string, ValidationRule|array<mixed>|string> */
    public function rules(): array
    {
        /** @var Sale $sale */
        $sale = $this->route('sale');

        return [
            'lines' => [
                'required',
                'array',
                'min:1',
                'max:'.config('child-limits.sale_lines.sale_id'),
                new BulkExists('sale_lines', 'id', 'sale_line_id', 'uuid', false, [
                    'organization_id' => currentOrganizationId(),
                    'sale_id'         => $sale->id,
                ]),
            ],
            'lines.*'              => ['required', 'array'],
            'lines.*.sale_line_id' => ['required', 'uuid', 'distinct'],
            ...$this->sourceRules('lines.*.sources'),
            'lines.*.sources' => ['present', 'array', 'max:'.config('child-limits.sale_line_sources.sale_line_id')],
        ];
    }

    /** @return list<callable(Validator): void> */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                $lines = $this->input('lines');

                if (!is_array($lines)) {
                    return;
                }

                foreach ($lines as $index => $line) {
                    if (is_array($line)) {
                        $this->validateSourcesUnique($validator, "lines.{$index}.sources", $line['sources'] ?? null);
                    }
                }
            },
        ];
    }
}
