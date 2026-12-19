<?php

declare(strict_types=1);

namespace Lahatre\Iam\Diagnostics;

use Laravel\Doctor\Diagnostic;
use Laravel\Doctor\EnvironmentMode;
use Laravel\Doctor\Results\DiagnosticResult;
use Laravel\Doctor\Results\Message;

class GoogleSignInIsConfigured extends Diagnostic
{
    public string $name = 'Google sign-in is configured';

    public string $group = 'services';

    /**
     * Get the diagnostic's named message definitions.
     *
     * @return array<string, string|Message>
     */
    protected function messages(): array
    {
        return [
            'not-configured' => 'No Google client id is set, so Google sign-in is off.',
            'missing'        => Message::make(
                summary: 'No Google client id is set, so users cannot sign in with Google.',
                remediation: 'Set GOOGLE_CLIENT_ID.',
            ),
            'configured' => 'The Google client id is set.',
        ];
    }

    /**
     * Run the diagnostic.
     */
    public function check(): DiagnosticResult
    {
        $clientId = config('services.google.client_id');

        if (is_string($clientId) && $clientId !== '') {
            return $this->pass('configured');
        }

        return EnvironmentMode::current()->isProduction() ? $this->fail('missing') : $this->skip('not-configured');
    }
}
