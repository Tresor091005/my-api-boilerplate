<?php

declare(strict_types=1);

namespace Lahatre\Catalog\Exceptions;

use Lahatre\Shared\Exceptions\AssertionException;

final class StockAdjustmentException extends AssertionException
{
    /**
     * @param  list<array{line: int, code: string, context: array<string, string>}>  $errors  line is
     *                                                                                        the position of the refused line
     */
    public static function linesRefused(array $errors): self
    {
        return new self(__('catalog::exceptions.stock_adjustment_lines_refused'), ['errors' => $errors]);
    }

    /** @param array<string, mixed> $context */
    private function __construct(string $message, array $context = [])
    {
        parent::__construct($message, $context);
    }
}
