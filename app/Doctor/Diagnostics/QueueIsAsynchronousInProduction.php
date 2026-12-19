<?php

declare(strict_types=1);

namespace App\Doctor\Diagnostics;

use Laravel\Doctor\Diagnostic;
use Laravel\Doctor\EnvironmentMode;
use Laravel\Doctor\Results\DiagnosticResult;
use Laravel\Doctor\Results\Message;

class QueueIsAsynchronousInProduction extends Diagnostic
{
    public string $name = 'Queue is asynchronous in production';

    public string $group = 'queue';

    /**
     * Get the diagnostic's named message definitions.
     *
     * @return array<string, string|Message>
     */
    protected function messages(): array
    {
        return [
            'synchronous' => Message::make(
                summary: 'Queued jobs run synchronously in production.',
                remediation: 'Set QUEUE_CONNECTION to a background driver such as redis.',
            ),
            'asynchronous' => 'Queued jobs do not run synchronously in production.',
        ];
    }

    /**
     * Run the diagnostic.
     */
    public function check(): DiagnosticResult
    {
        if (config('queue.default') === 'sync' && EnvironmentMode::current()->isProduction()) {
            return $this->warn('synchronous');
        }

        return $this->pass('asynchronous');
    }
}
