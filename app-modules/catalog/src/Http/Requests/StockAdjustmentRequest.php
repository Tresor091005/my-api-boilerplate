<?php

declare(strict_types=1);

namespace Lahatre\Catalog\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Lahatre\Catalog\Enums\StockAdjustmentMode;
use Lahatre\Shared\Rules\YmdDate;

final class StockAdjustmentRequest extends FormRequest
{
    /** @return array<string, ValidationRule|array<mixed>|string> */
    public function rules(): array
    {
        $isRelative = $this->input('mode') === StockAdjustmentMode::Relative->value;

        return [
            'mode'                      => ['required', Rule::enum(StockAdjustmentMode::class)],
            'reason'                    => ['required', 'string', 'max:500'],
            'lines'                     => ['required', 'array', 'min:1', 'max:100'],
            'lines.*'                   => ['required', 'array'],
            'lines.*.stock_location_id' => ['required', 'uuid'],
            'lines.*.catalog_item_id'   => ['required', 'uuid'],
            'lines.*.quantity'          => $isRelative
                ? ['required', 'integer', 'not_in:0', 'between:-1000000000,1000000000']
                : ['required', 'integer', 'between:0,1000000000'],
            'lines.*.unit_code' => ['required', 'string', 'max:100'],
            // a count corrects the quantity the user was shown; a difference stands whatever moved since
            'lines.*.expected_quantity' => $isRelative
                ? ['prohibited']
                : ['required', 'decimal:0,20', 'min:0', 'max:1000000000000'],
            'lines.*.stock_ids'          => ['nullable', 'array', 'max:100', 'distinct'],
            'lines.*.stock_ids.*'        => ['string', 'uuid'],
            'lines.*.expiration_date'    => ['nullable', new YmdDate],
            'lines.*.expiration_unknown' => ['nullable', 'boolean'],
            'lines.*.total_cost'         => ['nullable', 'decimal:0,8', 'min:0', 'max:1000000000000'],
        ];
    }
}
