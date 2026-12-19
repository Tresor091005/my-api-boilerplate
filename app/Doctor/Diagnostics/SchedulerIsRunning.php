<?php

declare(strict_types=1);

namespace App\Doctor\Diagnostics;

use App\Doctor\SchedulerHeartbeat;
use Laravel\Doctor\Diagnostic;
use Laravel\Doctor\Results\DiagnosticResult;
use Laravel\Doctor\Results\Message;

class SchedulerIsRunning extends Diagnostic
{
    public const int MAX_AGE_SECONDS = 180;

    public string $name = 'Scheduler is running';

    public string $group = 'docker';

    /**
     * Get the diagnostic's named message definitions.
     *
     * @return array<string, string|Message>
     */
    protected function messages(): array
    {
        return [
            'absent' => Message::make(
                summary: 'The scheduler never wrote its heartbeat, so scheduled tasks do not run.',
                remediation: 'Start the scheduler service (`docker compose up -d scheduler`) and wait one minute.',
            ),
            'stale' => Message::make(
                summary: 'The scheduler heartbeat is {age} seconds old, so scheduled tasks stopped running.',
                remediation: 'Restart the scheduler service (`docker compose restart scheduler`) and check its logs.',
            ),
            'beating' => 'The scheduler wrote its heartbeat less than 3 minutes ago.',
        ];
    }

    /**
     * Run the diagnostic.
     */
    public function check(): DiagnosticResult
    {
        $age = SchedulerHeartbeat::ageInSeconds();

        if ($age === null) {
            return $this->fail('absent');
        }

        return $age > self::MAX_AGE_SECONDS ? $this->fail('stale', ['age' => $age]) : $this->pass('beating');
    }
}
