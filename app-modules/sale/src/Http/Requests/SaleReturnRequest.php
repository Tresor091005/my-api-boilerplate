<?php

declare(strict_types=1);

namespace Lahatre\Sale\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;
use Lahatre\Sale\Models\Sale;
use Lahatre\Shared\Rules\BulkExists;

/** Writes a draft return whole; the service checks what was delivered and has not come back yet. */
final class SaleReturnRequest extends FormRequest
{
    /** @return array<string, ValidationRule|array<mixed>|string> */
    public function rules(): array
    {
        /** @var Sale $sale */
        $sale = $this->route('sale');
        $ofSale = ['organization_id' => currentOrganizationId(), 'sale_id' => $sale->id];

        return [
            'reason' => ['required', 'string', 'max:500'],
            'lines'  => [
                'required',
                'array',
                'min:1',
                'max:'.config('child-limits.sale_return_lines.return_id'),
                new BulkExists('sale_lines', 'id', 'sale_line_id', 'uuid', false, $ofSale),
                new BulkExists('sale_fulfillments', 'id', 'fulfillment_id', 'uuid', false, $ofSale),
            ],
            'lines.*'                   => ['required', 'array'],
            'lines.*.sale_line_id'      => ['required', 'uuid'],
            'lines.*.stock_location_id' => ['nullable', 'uuid'],
            // in the unit the line is sold in
            'lines.*.quantity' => ['required', 'integer', 'min:1', 'max:1000000000'],
            // the delivery and the lot the goods came from, when known
            'lines.*.fulfillment_id' => ['nullable', 'required_with:lines.*.stock_id', 'uuid'],
            'lines.*.stock_id'       => ['nullable', 'uuid'],
        ];
    }

    /** @return list<callable(Validator): void> */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                if ($validator->errors()->isNotEmpty()) {
                    return;
                }

                $seen = [];

                foreach ($this->input('lines') as $index => $line) {
                    $key = implode(':', array_map(fn (string $field): string => (string) ($line[$field] ?? ''), ['sale_line_id', 'stock_location_id', 'fulfillment_id', 'stock_id']));
                    if (isset($seen[$key])) {
                        $validator->errors()->add("lines.{$index}.sale_line_id", __('sale::validation.return_line_duplicate'));
                    }
                    $seen[$key] = true;
                }
            },
        ];
    }
}
