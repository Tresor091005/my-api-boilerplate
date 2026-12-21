<?php

declare(strict_types=1);

namespace Lahatre\Sale\Http\Requests\Concerns;

use Illuminate\Validation\Validator;

/** The shape of a line's sources; the service checks warehouses, tracking and quantities. */
trait ValidatesLineSources
{
    /** @return array<string, list<string>> */
    protected function sourceRules(string $path): array
    {
        return [
            $path                         => ['nullable', 'array', 'max:'.config('child-limits.sale_line_sources.sale_line_id')],
            "{$path}.*"                   => ['required', 'array'],
            "{$path}.*.stock_location_id" => ['required', 'uuid'],
            "{$path}.*.quantity"          => ['required', 'integer', 'min:1', 'max:1000000000'],
            "{$path}.*.stock_ids"         => ['nullable', 'array', 'min:1', 'max:50'],
            "{$path}.*.stock_ids.*"       => ['required', 'uuid'],
        ];
    }

    /**
     * Each warehouse once per line, each lot once per source.
     *
     * @param  mixed  $sources  the sources of one line, as sent
     */
    protected function validateSourcesUnique(Validator $validator, string $path, mixed $sources): void
    {
        if (!is_array($sources)) {
            return;
        }

        $warehouses = [];

        foreach ($sources as $index => $source) {
            if (!is_array($source)) {
                continue;
            }

            $warehouse = $source['stock_location_id'] ?? null;
            if (is_string($warehouse)) {
                if (isset($warehouses[$warehouse])) {
                    $validator->errors()->add("{$path}.{$index}.stock_location_id", __('sale::validation.source_warehouse_duplicate'));
                }
                $warehouses[$warehouse] = true;
            }

            $stockIds = $source['stock_ids'] ?? null;
            if (is_array($stockIds) && count($stockIds) !== count(array_unique(array_filter($stockIds, is_string(...))))) {
                $validator->errors()->add("{$path}.{$index}.stock_ids", __('sale::validation.source_lot_duplicate'));
            }
        }
    }
}
