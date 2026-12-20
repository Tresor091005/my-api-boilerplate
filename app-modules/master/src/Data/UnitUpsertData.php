<?php

declare(strict_types=1);

namespace Lahatre\Master\Data;

use Illuminate\Support\Collection;

final readonly class UnitUpsertData
{
    /** @param Collection<int, UnitData>|null $units */
    private function __construct(
        public ?string $groupId,
        public ?string $groupName,
        public ?Collection $units,
    ) {}

    /** @param array<string, mixed> $data */
    public static function fromArray(array $data): self
    {
        return new self(
            groupId: $data['group_id'] ?? null,
            groupName: $data['group_name'] ?? null,
            units: array_key_exists('units', $data) && $data['units'] !== null
                ? collect($data['units'])->map(fn (array $unit): UnitData => UnitData::fromArray($unit))
                : null,
        );
    }

    /** A new group or a unit without id is created. */
    public function creates(): bool
    {
        return $this->groupId === null || ($this->units?->contains(fn (UnitData $unit): bool => $unit->id === null) ?? false);
    }

    /** An existing group is renamed or a unit with id is changed. */
    public function updates(): bool
    {
        return $this->groupId !== null
            && ($this->groupName !== null || ($this->units?->contains(fn (UnitData $unit): bool => $unit->id !== null) ?? false));
    }
}
