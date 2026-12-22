<?php

declare(strict_types=1);

namespace Lahatre\ImportExport\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Traits\Localizable;
use Lahatre\ImportExport\Enums\RunFailure;
use Lahatre\ImportExport\Services\ExportRunner;
use Lahatre\Shared\Enums\QueueName;
use Throwable;

final class RunExport implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Localizable, Queueable;

    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [10, 60];

    /** @param string $locale Language of the column names. */
    public function __construct(
        public readonly string $exportId,
        public readonly string $locale,
    ) {
        $this->queue = QueueName::Bulk->value;
        $this->afterCommit();
    }

    public function handle(ExportRunner $runner): void
    {
        $this->withLocale($this->locale, fn () => $runner->run($this->exportId));
    }

    public function failed(?Throwable $exception): void
    {
        app(ExportRunner::class)->fail($this->exportId, RunFailure::Unexpected);
    }
}
