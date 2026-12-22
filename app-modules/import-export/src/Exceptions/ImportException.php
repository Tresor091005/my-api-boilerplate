<?php

declare(strict_types=1);

namespace Lahatre\ImportExport\Exceptions;

use Lahatre\ImportExport\Enums\RunFailure;
use Lahatre\Shared\Exceptions\AssertionException;

final class ImportException extends AssertionException
{
    /** @param list<string> $allowedGestures */
    public static function gestureNotAllowed(string $status, string $gesture, array $allowedGestures): self
    {
        return new self(__('import-export::exceptions.import_gesture_not_allowed'), [
            'status'           => $status,
            'gesture'          => $gesture,
            'allowed_gestures' => $allowedGestures,
        ]);
    }

    public static function fileRefused(RunFailure $failure): self
    {
        $message = match ($failure) {
            RunFailure::UnreadableFile => __('import-export::exceptions.file_refused.unreadable_file'),
            RunFailure::NoRows         => __('import-export::exceptions.file_refused.no_rows'),
            RunFailure::TooManyRows    => __('import-export::exceptions.file_refused.too_many_rows', ['rows' => (string) config('import-export.limits.rows')]),
            RunFailure::TooManyColumns => __('import-export::exceptions.file_refused.too_many_columns', ['columns' => (string) config('import-export.limits.columns')]),
            RunFailure::AccessRevoked  => __('import-export::exceptions.file_refused.access_revoked'),
            RunFailure::Unexpected     => __('import-export::exceptions.file_refused.unexpected'),
        };

        return new self($message, ['reason' => $failure->value]);
    }

    public static function fileNotStored(): self
    {
        return new self(__('import-export::exceptions.file_not_stored'));
    }

    public static function rejectionFileUnavailable(): self
    {
        return new self(__('import-export::exceptions.rejection_file_unavailable'));
    }

    /** @param array<string, mixed> $context */
    private function __construct(string $message, array $context = [])
    {
        parent::__construct($message, $context);
    }
}
