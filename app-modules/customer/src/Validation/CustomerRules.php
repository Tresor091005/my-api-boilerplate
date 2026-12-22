<?php

declare(strict_types=1);

namespace Lahatre\Customer\Validation;

use Carbon\CarbonImmutable;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Validation\Rules\Enum;
use Lahatre\Customer\Enums\CustomerType;
use Lahatre\Shared\Rules\YmdDate;

/** Rules of a customer's own fields, the same through the API and through an import. */
final class CustomerRules
{
    /**
     * @param  CarbonImmutable  $today  In the organization's timezone.
     * @return array<string, list<ValidationRule|Enum|string>>
     */
    public static function fields(CarbonImmutable $today): array
    {
        return [
            'reference'             => ['nullable', 'string', 'max:50'],
            'type'                  => [new Enum(CustomerType::class)],
            'name'                  => ['string', 'max:100'],
            'identification_number' => ['nullable', 'string', 'max:100'],
            'is_active'             => ['boolean'],
            'payment_due_date'      => [
                'bail',
                'nullable',
                new YmdDate,
                'after_or_equal:'.$today->toDateString(),
            ],
        ];
    }
}
