<?php

declare(strict_types=1);

namespace App\Doctor\Diagnostics;

use App\Support\EnvironmentFileInspector;
use Laravel\Doctor\Diagnostic;
use Laravel\Doctor\EnvironmentMode;
use Laravel\Doctor\Results\DiagnosticResult;
use Laravel\Doctor\Results\Message;

class EnvironmentFileMatchesExample extends Diagnostic
{
    public string $name = 'Environment matches .env.example';

    public string $group = 'configuration';

    /**
     * Get the diagnostic's named message definitions.
     *
     * @return array<string, string|Message>
     */
    protected function messages(): array
    {
        return [
            'missing-files' => Message::make(
                summary: 'The environment example file is missing.',
                remediation: 'Restore .env.example before checking environment consistency.',
            ),
            'mismatch' => Message::make(
                summary: 'The environment does not match .env.example.',
                remediation: 'Run `php artisan env:check` to inspect missing, extra, or empty variables.',
            ),
            'empty-values' => 'Some variables are present but empty, which is fine locally.',
            'matches'      => 'The environment matches .env.example.',
        ];
    }

    public function check(): DiagnosticResult
    {
        $examplePath = base_path('.env.example');

        if (!is_file($examplePath)) {
            return $this->fail('missing-files');
        }

        $environmentPath = is_file(base_path('.env')) ? base_path('.env') : null;
        $comparison = app(EnvironmentFileInspector::class)->compare($examplePath, $environmentPath);

        $emptyIsAllowed = !EnvironmentMode::current()->isProduction();

        if ($comparison['missing'] !== [] || $comparison['extra'] !== [] || (!$emptyIsAllowed && $comparison['empty'] !== [])) {
            return $this->fail('mismatch')->withDetails($this->formatDetails($comparison));
        }

        if ($comparison['empty'] !== []) {
            return $this->notice('empty-values')->withDetails($this->formatDetails(['empty' => $comparison['empty']]));
        }

        return $this->pass('matches');
    }

    /**
     * @param  array<string, list<string>>  $comparison
     */
    private function formatDetails(array $comparison): string
    {
        return collect($comparison)
            ->filter()
            ->map(fn (array $keys, string $type): string => ucfirst($type).': '.implode(', ', $keys))
            ->implode(PHP_EOL);
    }
}
