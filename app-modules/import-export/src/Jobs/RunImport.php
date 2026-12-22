<?php

declare(strict_types=1);

namespace Lahatre\ImportExport\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Traits\Localizable;
use Lahatre\ImportExport\Enums\RunFailure;
use Lahatre\ImportExport\Services\ImportRunner;
use Lahatre\Shared\Enums\QueueName;
use Throwable;

/** Checks or imports the rows of a file for a limited time, then queues itself again until the last row. */
final class RunImport implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Localizable, Queueable;

    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [10, 60];

    /** @param string $locale Language of the reasons written for the user. */
    public function __construct(
        public readonly string $importId,
        public readonly int $run,
        public readonly string $locale,
    ) {
        $this->queue = QueueName::Bulk->value;
        $this->afterCommit();
    }

    public function handle(ImportRunner $runner): void
    {
        $mustGoOn = $this->withLocale($this->locale, fn (): bool => $runner->run($this->importId, $this->run));

        if ($mustGoOn) {
            self::dispatch($this->importId, $this->run, $this->locale);
        }
    }

    public function failed(?Throwable $exception): void
    {
        app(ImportRunner::class)->fail($this->importId, $this->run, RunFailure::Unexpected);
    }
}
