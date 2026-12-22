<?php

declare(strict_types=1);

namespace Lahatre\ImportExport\ViewData;

use Lahatre\ImportExport\Enums\DateOrder;
use Lahatre\ImportExport\Enums\ImportMode;

/** A body for the check of an import, for the user to correct. */
final readonly class ImportSuggestion
{
    /**
     * @param  array<string, array{columns?: list<int>, value?: string, words?: array{yes: list<string>, no: list<string>}}>  $mapping
     * @param  string|null  $basedOn  The earlier import it repeats; null when it only comes from the headers.
     */
    public function __construct(
        public array $mapping,
        public ?string $matchOn,
        public ImportMode $mode,
        public DateOrder $dateOrder,
        public ?string $basedOn,
    ) {}

    /** @return array{mapping: object, match_on: string|null, mode: string, date_order: string, based_on: string|null} */
    public function toArray(): array
    {
        return [
            'mapping'    => (object) $this->mapping,
            'match_on'   => $this->matchOn,
            'mode'       => $this->mode->value,
            'date_order' => $this->dateOrder->value,
            'based_on'   => $this->basedOn,
        ];
    }
}
