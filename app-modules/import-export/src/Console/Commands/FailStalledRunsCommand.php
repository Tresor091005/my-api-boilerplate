<?php

declare(strict_types=1);

namespace Lahatre\ImportExport\Console\Commands;

use Illuminate\Console\Command;
use Lahatre\ImportExport\Services\StalledRunService;

final class FailStalledRunsCommand extends Command
{
    protected $signature = 'import-export:fail-stalled';

    public function __construct(private readonly StalledRunService $stalledRunService)
    {
        parent::__construct();
        $this->setDescription(__('import-export::console.fail_stalled.description'));
    }

    public function handle(): int
    {
        $this->info(__('import-export::console.fail_stalled.completed', ['count' => (string) $this->stalledRunService->fail()]));

        return self::SUCCESS;
    }
}
