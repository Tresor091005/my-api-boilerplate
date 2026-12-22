<?php

declare(strict_types=1);

namespace Lahatre\ImportExport\Exceptions;

use Lahatre\Shared\Exceptions\AssertionException;

final class DatasetException extends AssertionException
{
    public static function alreadyRegistered(string $key): self
    {
        return new self(__('import-export::exceptions.dataset_already_registered'), ['dataset' => $key]);
    }

    public static function notImportable(string $key): self
    {
        return new self(__('import-export::exceptions.dataset_not_importable'), ['dataset' => $key]);
    }

    public static function notExportable(string $key): self
    {
        return new self(__('import-export::exceptions.dataset_not_exportable'), ['dataset' => $key]);
    }

    /** @param array<string, mixed> $context */
    private function __construct(string $message, array $context = [])
    {
        parent::__construct($message, $context);
    }
}
