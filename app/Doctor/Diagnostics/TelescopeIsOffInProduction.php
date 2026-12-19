<?php

declare(strict_types=1);

namespace App\Doctor\Diagnostics;

use Laravel\Doctor\Diagnostic;
use Laravel\Doctor\EnvironmentMode;
use Laravel\Doctor\Results\DiagnosticResult;
use Laravel\Doctor\Results\Message;

class TelescopeIsOffInProduction extends Diagnostic
{
    public string $name = 'Telescope is off in production';

    public string $group = 'security';

    /**
     * Get the diagnostic's named message definitions.
     *
     * @return array<string, string|Message>
     */
    protected function messages(): array
    {
        return [
            'enabled' => Message::make(
                summary: 'Telescope is enabled in production; it records requests, queries and payloads.',
                remediation: 'Set TELESCOPE_ENABLED=false.',
            ),
            'off'            => 'Telescope is not recording in production.',
            'not-production' => 'Not in production; Telescope may be on.',
        ];
    }

    /**
     * Run the diagnostic.
     */
    public function check(): DiagnosticResult
    {
        if (!EnvironmentMode::current()->isProduction()) {
            return $this->pass('not-production');
        }

        return config('telescope.enabled') ? $this->fail('enabled') : $this->pass('off');
    }
}
