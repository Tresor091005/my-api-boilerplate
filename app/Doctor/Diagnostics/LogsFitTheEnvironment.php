<?php

declare(strict_types=1);

namespace App\Doctor\Diagnostics;

use Laravel\Doctor\Diagnostic;
use Laravel\Doctor\EnvironmentMode;
use Laravel\Doctor\Results\DiagnosticResult;
use Laravel\Doctor\Results\Message;

class LogsFitTheEnvironment extends Diagnostic
{
    public string $name = 'Logs fit the environment';

    public string $group = 'security';

    /**
     * Get the diagnostic's named message definitions.
     *
     * @return array<string, string|Message>
     */
    protected function messages(): array
    {
        return [
            'local' => 'Not in production; any log setup is fine.',
            'unfit' => Message::make(
                summary: 'Logging is not fit for production: {problems}',
                remediation: 'Set LOG_CHANNEL=stderr, LOG_LEVEL=info and LOG_DEPRECATIONS_CHANNEL=null.',
            ),
            'deprecations' => Message::make(
                summary: 'Deprecation warnings are logged to the [{channel}] channel.',
                remediation: 'Set LOG_DEPRECATIONS_CHANNEL=null.',
            ),
            'fit' => 'Logs go to the container output at [{level}] level or higher.',
        ];
    }

    /**
     * Run the diagnostic.
     */
    public function check(): DiagnosticResult
    {
        if (!EnvironmentMode::current()->isProduction()) {
            return $this->pass('local');
        }

        $problems = [];
        $channels = $this->channelsOf((string) config('logging.default'));

        foreach ($channels as $channel) {
            $driver = config("logging.channels.{$channel}.driver");
            $level = config("logging.channels.{$channel}.level");

            if (in_array($driver, ['single', 'daily'], true)) {
                $problems[] = "channel [{$channel}] writes a log file;";
            }

            if ($level === 'debug') {
                $problems[] = "channel [{$channel}] logs at debug level;";
            }
        }

        if ($problems !== []) {
            return $this->fail('unfit', ['problems' => implode(' ', $problems)]);
        }

        $deprecations = config('logging.deprecations.channel');

        if ($deprecations !== null && $deprecations !== 'null') {
            return $this->warn('deprecations', ['channel' => (string) $deprecations]);
        }

        return $this->pass('fit', ['level' => (string) config('logging.channels.'.($channels[0] ?? '').'.level', 'debug')]);
    }

    /**
     * The channel itself, or every channel inside it when it is a stack.
     *
     * @param  array<int, string>  $seen
     * @return array<int, string>
     */
    private function channelsOf(string $channel, array $seen = []): array
    {
        if (in_array($channel, $seen, true)) {
            return [];
        }

        if (config("logging.channels.{$channel}.driver") !== 'stack') {
            return [$channel];
        }

        $seen[] = $channel;
        $channels = [];

        foreach ((array) config("logging.channels.{$channel}.channels", []) as $inner) {
            $channels = [...$channels, ...$this->channelsOf((string) $inner, $seen)];
        }

        return $channels;
    }
}
