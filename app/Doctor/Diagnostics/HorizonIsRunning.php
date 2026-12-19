<?php

declare(strict_types=1);

namespace App\Doctor\Diagnostics;

use Laravel\Doctor\Diagnostic;
use Laravel\Doctor\Results\DiagnosticResult;
use Laravel\Doctor\Results\Message;
use Laravel\Horizon\Contracts\MasterSupervisorRepository;
use Throwable;

class HorizonIsRunning extends Diagnostic
{
    public string $name = 'Horizon is running';

    public string $group = 'docker';

    /**
     * Get the diagnostic's named message definitions.
     *
     * @return array<string, string|Message>
     */
    protected function messages(): array
    {
        return [
            'not-redis'   => 'The queue does not use Redis, so Horizon is not expected.',
            'unavailable' => Message::make(
                summary: 'Horizon cannot be read from Redis: {error}',
                remediation: 'Check the Redis connection, then run this diagnostic again.',
            ),
            'absent' => Message::make(
                summary: 'No Horizon master supervisor reports in Redis, so queued jobs are not processed.',
                remediation: 'Start the Horizon service (`docker compose up -d horizon`) and check its logs.',
            ),
            'paused' => Message::make(
                summary: 'Horizon is paused, so queued jobs wait.',
                remediation: 'Run `php artisan horizon:continue`.',
            ),
            'running' => 'A Horizon master supervisor is running.',
        ];
    }

    /**
     * Run the diagnostic.
     */
    public function check(): DiagnosticResult
    {
        if (config('queue.default') !== 'redis') {
            return $this->skip('not-redis');
        }

        try {
            $masters = array_values((array) app(MasterSupervisorRepository::class)->all());
        } catch (Throwable $exception) {
            return $this->fail('unavailable', ['error' => $exception->getMessage()]);
        }

        if ($masters === []) {
            return $this->fail('absent');
        }

        foreach ($masters as $master) {
            if (($master->status ?? null) === 'running') {
                return $this->pass('running');
            }
        }

        return $this->warn('paused');
    }
}
