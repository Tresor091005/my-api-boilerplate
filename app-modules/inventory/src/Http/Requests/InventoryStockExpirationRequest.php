<?php

declare(strict_types=1);

namespace Lahatre\Inventory\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Lahatre\Shared\Rules\YmdDate;

class InventoryStockExpirationRequest extends FormRequest
{
    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        // which of the two the lot accepts depends on its item, checked by the service
        return [
            'expiration_date'    => ['nullable', new YmdDate],
            'expiration_unknown' => ['nullable', 'boolean'],
        ];
    }
}
