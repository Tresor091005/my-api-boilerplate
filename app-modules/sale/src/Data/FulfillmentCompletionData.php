<?php

declare(strict_types=1);

namespace Lahatre\Sale\Data;

use Illuminate\Support\Collection;

final readonly class FulfillmentCompletionData
{
    /** @param Collection<int, FulfillmentLossData> $losses */
    private function __construct(
        public Collection $losses,
        public ?string $lossReason,
    ) {}

    /** @param array<string, mixed> $data */
    public static function fromArray(array $data): self
    {
        return new self(
            losses: collect($data['losses'] ?? [])->values()->map(FulfillmentLossData::fromArray(...)),
            lossReason: isset($data['loss_reason']) ? (string) $data['loss_reason'] : null,
        );
    }
}
