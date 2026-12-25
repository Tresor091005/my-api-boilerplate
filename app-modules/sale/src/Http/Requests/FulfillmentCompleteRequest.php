<?php

declare(strict_types=1);

namespace Lahatre\Sale\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;
use Lahatre\Sale\Models\Fulfillment;
use Lahatre\Shared\Rules\BulkExists;

/** Hands a ready fulfillment over, saying what was lost on the way; the service checks what each line hands over. */
final class FulfillmentCompleteRequest extends FormRequest
{
    /** @return array<string, ValidationRule|array<mixed>|string> */
    public function rules(): array
    {
        /** @var Fulfillment $fulfillment */
        $fulfillment = $this->route('fulfillment');

        return [
            'losses' => [
                'sometimes',
                'array',
                'max:'.config('child-limits.sale_fulfillment_lines.fulfillment_id'),
                new BulkExists('sale_fulfillment_lines', 'id', 'fulfillment_line_id', 'uuid', false, [
                    'organization_id' => currentOrganizationId(),
                    'fulfillment_id'  => $fulfillment->id,
                ]),
            ],
            'losses.*'                     => ['required', 'array'],
            'losses.*.fulfillment_line_id' => ['required', 'uuid'],
            // the lot the goods lost came from, when it is known
            'losses.*.stock_id' => ['nullable', 'uuid'],
            // in the unit the line is sold in
            'losses.*.quantity' => ['required', 'integer', 'min:1', 'max:1000000000'],
            'loss_reason'       => ['exclude_without:losses', 'required_with:losses', 'string', 'max:500'],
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

                foreach ($this->input('losses', []) as $index => $loss) {
                    $key = $loss['fulfillment_line_id'].':'.($loss['stock_id'] ?? '');
                    if (isset($seen[$key])) {
                        $validator->errors()->add("losses.{$index}.stock_id", __('sale::validation.loss_duplicate'));
                    }
                    $seen[$key] = true;
                }
            },
        ];
    }
}
