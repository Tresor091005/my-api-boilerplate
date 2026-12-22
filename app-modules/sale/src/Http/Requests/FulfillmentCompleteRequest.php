<?php

declare(strict_types=1);

namespace Lahatre\Sale\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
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
            'losses.*.fulfillment_line_id' => ['required', 'uuid', 'distinct'],
            // in the unit the line is sold in
            'losses.*.quantity' => ['required', 'integer', 'min:1', 'max:1000000000'],
            'loss_reason'       => ['exclude_without:losses', 'required_with:losses', 'string', 'max:500'],
        ];
    }
}
