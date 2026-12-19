<?php

declare(strict_types=1);

namespace App\Doctor\Diagnostics;

use Laravel\Doctor\Diagnostic;
use Laravel\Doctor\EnvironmentMode;
use Laravel\Doctor\Results\DiagnosticResult;
use Laravel\Doctor\Results\Message;

class NightwatchIsActiveInProduction extends Diagnostic
{
    public string $name = 'Nightwatch is active in production';

    public string $group = 'monitoring';

    /**
     * Get the diagnostic's named message definitions.
     *
     * @return array<string, string|Message>
     */
    protected function messages(): array
    {
        return [
            'not-production' => 'Not in production; Nightwatch may be off.',
            'disabled'       => Message::make(
                summary: 'Nightwatch is disabled in production; errors and slow requests are not reported.',
                remediation: 'Set NIGHTWATCH_ENABLED=true.',
            ),
            'no-token' => Message::make(
                summary: 'Nightwatch has no token in production.',
                remediation: 'Set NIGHTWATCH_TOKEN from the Nightwatch application settings.',
            ),
            'agent-unreachable' => Message::make(
                summary: 'The Nightwatch agent does not accept connections at {address}.',
                remediation: 'Start the agent (`php artisan nightwatch:agent`, the `nightwatch` service) and check NIGHTWATCH_INGEST_URI.',
            ),
            'active' => 'Nightwatch is enabled and its agent answers at {address}.',
        ];
    }

    /**
     * Run the diagnostic.
     */
    public function check(): DiagnosticResult
    {
        if (!EnvironmentMode::current()->isProduction()) {
            return $this->skip('not-production');
        }

        if (!config('nightwatch.enabled')) {
            return $this->fail('disabled');
        }

        if ((string) config('nightwatch.token') === '') {
            return $this->fail('no-token');
        }

        $address = (string) config('nightwatch.ingest.uri');
        $separator = strrpos($address, ':');
        $host = $separator === false ? $address : substr($address, 0, $separator);
        $port = $separator === false ? 2407 : (int) substr($address, $separator + 1);
        $socket = @fsockopen($host, $port, $errorCode, $errorMessage, 2);

        if ($socket === false) {
            return $this->fail('agent-unreachable', ['address' => $address])->withDetails((string) $errorMessage);
        }

        fclose($socket);

        return $this->pass('active', ['address' => $address]);
    }
}
