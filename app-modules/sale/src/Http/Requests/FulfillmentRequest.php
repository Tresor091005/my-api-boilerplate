<?php

declare(strict_types=1);

namespace Lahatre\Sale\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;
use Lahatre\Sale\Models\Sale;
use Lahatre\Shared\Rules\BulkExists;

/** Creates or replaces a draft fulfillment; the service checks warehouses, sources and what is left to deliver. */
final class FulfillmentRequest extends FormRequest
{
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
                'max:'.config('child-limits.sale_fulfillment_lines.fulfillment_id'),
                new BulkExists('sale_lines', 'id', 'sale_line_id', 'uuid', false, [
                    'organization_id' => currentOrganizationId(),
                    'sale_id'         => $sale->id,
                ]),
            ],
            'lines.*'                   => ['required', 'array'],
            'lines.*.sale_line_id'      => ['required', 'uuid'],
            'lines.*.stock_location_id' => ['nullable', 'uuid'],
            // in the unit the line is sold in
            'lines.*.quantity'    => ['required', 'integer', 'min:1', 'max:1000000000'],
            'lines.*.stock_ids'   => ['nullable', 'array', 'min:1', 'max:50'],
            'lines.*.stock_ids.*' => ['required', 'uuid'],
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

                $seen = [];

                foreach ($lines as $index => $line) {
                    if (!is_array($line) || !is_string($line['sale_line_id'] ?? null)) {
                        continue;
                    }

                    $key = $line['sale_line_id'].':'.(is_string($line['stock_location_id'] ?? null) ? $line['stock_location_id'] : '');
                    if (isset($seen[$key])) {
                        $validator->errors()->add("lines.{$index}.stock_location_id", __('sale::validation.fulfillment_line_duplicate'));
                    }
                    $seen[$key] = true;

                    $stockIds = $line['stock_ids'] ?? null;
                    if (is_array($stockIds) && count($stockIds) !== count(array_unique(array_filter($stockIds, is_string(...))))) {
                        $validator->errors()->add("lines.{$index}.stock_ids", __('sale::validation.source_lot_duplicate'));
                    }
                }
            },
        ];
    }
}
