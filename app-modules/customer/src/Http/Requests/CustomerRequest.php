<?php

declare(strict_types=1);

namespace Lahatre\Customer\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;
use Lahatre\Customer\Enums\CustomerType;
use Lahatre\Customer\Validation\CustomerRules;
use Lahatre\Organization\Contracts\OrganizationInterface;

class CustomerRequest extends FormRequest
{
    protected function prepareForValidation(): void
    {
        if (is_string($this->input('reference'))) {
            $this->merge(['reference' => Str::sanitize($this->input('reference'))]);
        }
    }

    /** @return array<string, ValidationRule|array<mixed>|string> */
    public function rules(OrganizationInterface $organizations): array
    {
        // on update an omitted field is kept, so only create requires them
        $presence = $this->route('customer') !== null ? [] : ['required'];

        $fields = CustomerRules::fields($organizations->today(currentOrganizationId()));

        return [
            ...$fields,
            'type'           => [...$presence, ...$fields['type']],
            'name'           => [...$presence, ...$fields['name']],
            'is_active'      => [...$presence, ...$fields['is_active']],
            'price_level_id' => [
                'nullable',
                'uuid',
                Rule::exists('catalog_price_levels', 'id')
                    ->where('organization_id', currentOrganizationId())
                    ->whereNull('deleted_at'),
            ],
        ];
    }

    /** @return array<int, callable(Validator): void> */
    public function after(): array
    {
        return [function (Validator $validator): void {
            if ($this->input('type') === CustomerType::Company->value && blank($this->input('identification_number'))) {
                $validator->errors()->add('identification_number', __('customer::validation.company_identification_required'));
            }
        }];
    }
}
