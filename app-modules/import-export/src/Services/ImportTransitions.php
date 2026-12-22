<?php

declare(strict_types=1);

namespace Lahatre\ImportExport\Services;

use Lahatre\ImportExport\Data\ImportTransitionContext;
use Lahatre\ImportExport\Enums\ImportEvent;
use Lahatre\ImportExport\Enums\ImportStatus;
use Lahatre\ImportExport\Exceptions\ImportException;
use Lahatre\ImportExport\Models\Import;
use Lahatre\Shared\StateMachine\StateMachine;
use Lahatre\Shared\StateMachine\StateMachineValue;
use Lahatre\Shared\StateMachine\TransitionFailure;

/** Moves an import from one status to the next, on a locked row the caller saves. */
final readonly class ImportTransitions
{
    public function __construct(private StateMachine $importStateMachine) {}

    /** @throws ImportException If the status does not allow the event. */
    public function apply(Import $import, ImportEvent $event): void
    {
        $import->status = $this->target($import, $event);
    }

    /** @throws ImportException If the status does not allow the event. */
    public function assertAllows(Import $import, ImportEvent $event): void
    {
        $this->target($import, $event);
    }

    /** @throws ImportException */
    private function target(Import $import, ImportEvent $event): ImportStatus
    {
        $result = $this->importStateMachine
            ->actor($import->status, new ImportTransitionContext(
                isConfirmed: $import->confirmed_at !== null,
                hasRowsToWrite: $import->hasRowsToWrite(),
                hasRejections: $import->rejected_count > 0,
            ))
            ->trigger($event, fn (TransitionFailure $failure): ImportException => ImportException::gestureNotAllowed(
                StateMachineValue::normalize($failure->state),
                StateMachineValue::normalize($failure->event),
                array_map(StateMachineValue::normalize(...), $failure->allowedEvents),
            ));

        return ImportStatus::from(StateMachineValue::normalize($result->to));
    }
}
