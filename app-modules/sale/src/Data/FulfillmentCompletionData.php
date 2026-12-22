<?php

declare(strict_types=1);

namespace Lahatre\Sale\Data;

use Illuminate\Support\Collection;

final readonly class FulfillmentCompletionData
{
    /** @param Collection<string, int> $losses in the unit the line is sold in, keyed by fulfillment line id */
    private function __construct(
        public Collection $losses,
        public ?string $lossReason,
    ) {}

    /** @param array<string, mixed> $data */
    public static function fromArray(array $data): self
    {
        return new self(
            losses: collect($data['losses'] ?? [])
                ->mapWithKeys(fn (array $loss): array => [(string) $loss['fulfillment_line_id'] => (int) $loss['quantity']]),
            lossReason: isset($data['loss_reason']) ? (string) $data['loss_reason'] : null,
        );
    }
}
