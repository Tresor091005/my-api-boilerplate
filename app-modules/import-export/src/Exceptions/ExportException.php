<?php

declare(strict_types=1);

namespace Lahatre\ImportExport\Exceptions;

use Lahatre\Shared\Exceptions\AssertionException;

final class ExportException extends AssertionException
{
    public static function fileUnavailable(string $status): self
    {
        return new self(__('import-export::exceptions.export_file_unavailable'), ['status' => $status]);
    }

    /** @param array<string, mixed> $context */
    private function __construct(string $message, array $context = [])
    {
        parent::__construct($message, $context);
    }
}
