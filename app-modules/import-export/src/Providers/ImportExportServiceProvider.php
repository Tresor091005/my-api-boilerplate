<?php

declare(strict_types=1);

namespace Lahatre\ImportExport\Providers;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\ServiceProvider;
use Lahatre\ImportExport\Console\Commands\FailStalledRunsCommand;
use Lahatre\ImportExport\Console\Commands\PurgeImportExportCommand;
use Lahatre\ImportExport\Data\ImportTransitionContext;
use Lahatre\ImportExport\Diagnostics\DuckDbIsUsable;
use Lahatre\ImportExport\Enums\ImportEvent;
use Lahatre\ImportExport\Enums\ImportStatus;
use Lahatre\ImportExport\Registries\DatasetRegistry;
use Lahatre\ImportExport\Services\ImportTransitions;
use Lahatre\Shared\StateMachine\StateMachine;
use Laravel\Doctor\Facades\Doctor;

class ImportExportServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../../config/import-export.php', 'import-export');
        $this->app->singleton(DatasetRegistry::class);
        $this->app->singleton('import-export.import.state.machine', static fn (): StateMachine => self::importStateMachine());
        $this->app->when(ImportTransitions::class)
            ->needs(StateMachine::class)
            ->give(static fn (Application $app): StateMachine => $app->make('import-export.import.state.machine'));
        $this->commands([FailStalledRunsCommand::class, PurgeImportExportCommand::class]);
    }

    public function boot(Schedule $schedule): void
    {
        Doctor::diagnostics([DuckDbIsUsable::class]);

        $schedule
            ->command('import-export:fail-stalled')
            ->hourly()
            ->onOneServer()
            ->runInBackground()
            ->withoutOverlapping();

        $schedule
            ->command('import-export:purge')
            ->dailyAt('02:45')
            ->onOneServer()
            ->runInBackground()
            ->withoutOverlapping();
    }

    private static function importStateMachine(): StateMachine
    {
        $confirmed = static fn (?object $context): bool => $context instanceof ImportTransitionContext && $context->isConfirmed;
        $neverConfirmed = static fn (?object $context): bool => $context instanceof ImportTransitionContext && !$context->isConfirmed;
        $worthImporting = static fn (?object $context): bool => $context instanceof ImportTransitionContext && $context->hasRowsToWrite;
        $clean = static fn (?object $context): bool => $context instanceof ImportTransitionContext && !$context->hasRejections;
        $withRejections = static fn (?object $context): bool => $context instanceof ImportTransitionContext && $context->hasRejections;

        return StateMachine::define(ImportStatus::Draft, ImportEvent::class, ImportTransitionContext::class)
            ->from(ImportStatus::Draft)
            ->addTransition(ImportEvent::ChangeLayout, ImportStatus::Draft)
            ->addTransition(ImportEvent::Check, ImportStatus::Checking)
            ->addTransition(ImportEvent::Cancel, ImportStatus::Cancelled)
            ->from(ImportStatus::Checking)
            ->addTransition(ImportEvent::Finish, ImportStatus::Checked)
            ->addTransition(ImportEvent::Fail, ImportStatus::Failed)
            ->addTransition(ImportEvent::Cancel, ImportStatus::Cancelled)
            ->from(ImportStatus::Checked)
            ->addTransition(ImportEvent::ChangeLayout, ImportStatus::Draft)
            ->addTransition(ImportEvent::Check, ImportStatus::Checking)
            ->addTransition(ImportEvent::Confirm, ImportStatus::Importing, $worthImporting)
            ->addTransition(ImportEvent::Cancel, ImportStatus::Cancelled)
            ->from(ImportStatus::Importing)
            ->addTransition(ImportEvent::Finish, ImportStatus::Completed, $clean)
            ->addTransition(ImportEvent::Finish, ImportStatus::CompletedWithErrors, $withRejections)
            ->addTransition(ImportEvent::Fail, ImportStatus::Failed)
            ->addTransition(ImportEvent::Cancel, ImportStatus::Cancelled)
            // rows may already be written once confirmed: go on, never start over
            ->from(ImportStatus::Failed)
            ->addTransition(ImportEvent::ChangeLayout, ImportStatus::Draft, $neverConfirmed)
            ->addTransition(ImportEvent::Check, ImportStatus::Checking, $neverConfirmed)
            ->addTransition(ImportEvent::Resume, ImportStatus::Importing, $confirmed)
            ->addTransition(ImportEvent::Cancel, ImportStatus::Cancelled)
            ->freeze();
    }
}
