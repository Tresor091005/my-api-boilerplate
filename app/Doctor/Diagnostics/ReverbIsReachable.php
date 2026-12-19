<?php

declare(strict_types=1);

namespace App\Doctor\Diagnostics;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Laravel\Doctor\Diagnostic;
use Laravel\Doctor\EnvironmentMode;
use Laravel\Doctor\Results\DiagnosticResult;
use Laravel\Doctor\Results\Message;

class ReverbIsReachable extends Diagnostic
{
    public string $name = 'Reverb is reachable';

    public string $group = 'docker';

    /**
     * Get the diagnostic's named message definitions.
     *
     * @return array<string, string|Message>
     */
    protected function messages(): array
    {
        return [
            'not-reverb'  => 'Broadcasting does not use Reverb.',
            'unreachable' => Message::make(
                summary: 'The application cannot connect to Reverb at {address}.',
                remediation: 'Start the Reverb service (`docker compose up -d reverb`) and check REVERB_HOST and REVERB_PORT.',
            ),
            'public-unconfigured' => Message::make(
                summary: 'The public Reverb address clients use is not configured.',
                remediation: 'Set VITE_REVERB_HOST, VITE_REVERB_PORT and VITE_REVERB_SCHEME.',
            ),
            'public-unreachable' => Message::make(
                summary: 'Clients cannot reach Reverb at {url}.',
                remediation: 'Check the proxy or load balancer in front of Reverb and the VITE_REVERB_* values.',
            ),
            'reachable' => 'Reverb answers.',
        ];
    }

    /**
     * Run the diagnostic.
     */
    public function check(): DiagnosticResult
    {
        if (config('broadcasting.default') !== 'reverb') {
            return $this->skip('not-reverb');
        }

        $host = (string) config('broadcasting.connections.reverb.options.host');
        $port = (int) config('broadcasting.connections.reverb.options.port');

        if (!$this->canConnect($host, $port)) {
            return $this->fail('unreachable', ['address' => "{$host}:{$port}"]);
        }

        if (!EnvironmentMode::current()->isProduction()) {
            return $this->pass('reachable');
        }

        $publicHost = (string) config('frontend.reverb.host');

        if ($publicHost === '') {
            return $this->fail('public-unconfigured');
        }

        $url = config('frontend.reverb.scheme')."://{$publicHost}:".config('frontend.reverb.port');

        try {
            Http::timeout(3)->get($url);
        } catch (ConnectionException) {
            return $this->fail('public-unreachable', ['url' => $url]);
        }

        return $this->pass('reachable');
    }

    /**
     * Whether a TCP connection opens within two seconds.
     */
    private function canConnect(string $host, int $port): bool
    {
        $socket = @fsockopen($host, $port, $errorCode, $errorMessage, 2);

        if ($socket === false) {
            return false;
        }

        fclose($socket);

        return true;
    }
}
