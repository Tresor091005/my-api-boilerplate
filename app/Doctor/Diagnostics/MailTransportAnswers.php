<?php

declare(strict_types=1);

namespace App\Doctor\Diagnostics;

use Laravel\Doctor\Diagnostic;
use Laravel\Doctor\EnvironmentMode;
use Laravel\Doctor\Results\DiagnosticResult;
use Laravel\Doctor\Results\Message;

class MailTransportAnswers extends Diagnostic
{
    public string $name = 'Mail transport answers';

    public string $group = 'services';

    /**
     * Get the diagnostic's named message definitions.
     *
     * @return array<string, string|Message>
     */
    protected function messages(): array
    {
        return [
            'no-real-mailer' => Message::make(
                summary: 'The mailer [{mailer}] does not deliver mail, but sign-in codes are sent by mail.',
                remediation: 'Set MAIL_MAILER to a real transport such as smtp, ses, postmark or resend.',
            ),
            'local-mailer' => 'The mailer [{mailer}] does not deliver mail; fine locally.',
            'unreachable'  => Message::make(
                summary: 'The application cannot connect to the SMTP server at {address}.',
                remediation: 'Check MAIL_HOST and MAIL_PORT, and that the mail service is running.',
            ),
            'configuration-only' => 'The mailer [{mailer}] uses the [{transport}] transport; only its configuration is checked, not the connection.',
            'answers'            => 'The SMTP server at {address} accepts connections.',
        ];
    }

    /**
     * Run the diagnostic.
     */
    public function check(): DiagnosticResult
    {
        $mailer = (string) config('mail.default');
        $transport = (string) config("mail.mailers.{$mailer}.transport", $mailer);

        if (in_array($transport, ['log', 'array'], true)) {
            return EnvironmentMode::current()->isProduction()
                ? $this->fail('no-real-mailer', ['mailer' => $mailer])
                : $this->pass('local-mailer', ['mailer' => $mailer]);
        }

        if ($transport !== 'smtp') {
            return $this->notice('configuration-only', ['mailer' => $mailer, 'transport' => $transport]);
        }

        [$host, $port] = $this->smtpAddress($mailer);
        $socket = @fsockopen($host, $port, $errorCode, $errorMessage, 3);

        if ($socket === false) {
            return $this->fail('unreachable', ['address' => "{$host}:{$port}"])->withDetails((string) $errorMessage);
        }

        fclose($socket);

        return $this->pass('answers', ['address' => "{$host}:{$port}"]);
    }

    /**
     * The SMTP host and port, from the mailer's URL when it has one.
     *
     * @return array{0: string, 1: int}
     */
    private function smtpAddress(string $mailer): array
    {
        $url = config("mail.mailers.{$mailer}.url");
        $parts = is_string($url) && $url !== '' ? parse_url($url) : false;

        if (is_array($parts) && isset($parts['host'])) {
            return [$parts['host'], $parts['port'] ?? (($parts['scheme'] ?? '') === 'smtps' ? 465 : 25)];
        }

        return [(string) config("mail.mailers.{$mailer}.host"), (int) config("mail.mailers.{$mailer}.port")];
    }
}
