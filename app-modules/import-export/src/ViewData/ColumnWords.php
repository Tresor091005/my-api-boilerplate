<?php

declare(strict_types=1);

namespace Lahatre\ImportExport\ViewData;

/** The different texts of a column, for the user to say which mean yes and which mean no. */
final readonly class ColumnWords
{
    /**
     * @param  list<array{text: string, rows: int, means: bool|null}>  $words  The most frequent first; `means` is null when the text is not understood.
     * @param  bool  $isComplete  Whether the column holds no other text.
     */
    public function __construct(
        public array $words,
        public bool $isComplete,
    ) {}

    /** @return array{words: list<array{text: string, rows: int, means: bool|null}>, is_complete: bool} */
    public function toArray(): array
    {
        return ['words' => $this->words, 'is_complete' => $this->isComplete];
    }
}
