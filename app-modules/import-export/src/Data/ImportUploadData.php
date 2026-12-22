<?php

declare(strict_types=1);

namespace Lahatre\ImportExport\Data;

use Illuminate\Http\UploadedFile;

final readonly class ImportUploadData
{
    private function __construct(
        public string $dataset,
        public UploadedFile $file,
    ) {}

    /** @param array<string, mixed> $data */
    public static function fromArray(array $data): self
    {
        return new self(dataset: $data['dataset'], file: $data['file']);
    }
}
