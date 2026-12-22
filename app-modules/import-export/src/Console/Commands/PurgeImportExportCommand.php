<?php

declare(strict_types=1);

namespace Lahatre\ImportExport\Console\Commands;

use Illuminate\Console\Command;
use Lahatre\ImportExport\Services\PurgeService;

final class PurgeImportExportCommand extends Command
{
    protected $signature = 'import-export:purge';

    public function __construct(private readonly PurgeService $purgeService)
    {
        parent::__construct();
        $this->setDescription(__('import-export::console.purge.description'));
    }

    public function handle(): int
    {
        $purged = $this->purgeService->purge();
        $this->info(__('import-export::console.purge.completed', [
            'imports' => (string) $purged['imports'],
            'exports' => (string) $purged['exports'],
        ]));

        return self::SUCCESS;
    }
}
