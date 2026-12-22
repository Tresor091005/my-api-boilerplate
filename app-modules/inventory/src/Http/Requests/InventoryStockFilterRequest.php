<?php

declare(strict_types=1);

namespace Lahatre\Inventory\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Lahatre\Shared\Rules\YmdDate;

class InventoryStockFilterRequest extends FormRequest
{
    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'per_page'             => ['integer', 'min:1', 'max:100'],
            'cursor'               => ['nullable', 'string'],
            'item_id'              => ['nullable', 'array', 'max:100'],
            'item_id.*'            => ['uuid'],
            'location_id'          => ['nullable', 'array', 'max:100'],
            'location_id.*'        => ['uuid'],
            'expiring_before'      => ['nullable', new YmdDate],
            'expiring_within_days' => ['nullable', 'integer', 'min:1', 'max:365'],
            // the lots of items that expire whose date is not known
            'expiration_unknown' => ['nullable', 'boolean'],
            'has_remaining'      => ['nullable', 'boolean'],
            'has_on_hand'        => ['nullable', 'boolean'],
            // deduction: grouped by item and location, each group in the order an outgoing movement takes it
            'sort_by' => ['string', Rule::in(['id', 'deduction'])],
        ];
    }

    protected function prepareForValidation(): void
    {
        foreach (['item_id', 'location_id'] as $key) {
            if (is_string($this->input($key))) {
                $this->merge([$key => [$this->input($key)]]);
            }
        }
    }
}
