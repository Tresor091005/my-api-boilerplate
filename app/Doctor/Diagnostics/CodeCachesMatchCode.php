<?php

declare(strict_types=1);

namespace App\Doctor\Diagnostics;

use Lahatre\ResponseSelection\Declaration\ResponseDeclarationRegistry;
use Lahatre\Shared\Registries\MorphMapRegistry;
use Laravel\Doctor\Diagnostic;
use Laravel\Doctor\EnvironmentMode;
use Laravel\Doctor\Results\DiagnosticResult;
use Laravel\Doctor\Results\Message;
use Throwable;

class CodeCachesMatchCode extends Diagnostic
{
    public string $name = 'Code caches match the code';

    public string $group = 'application';

    /**
     * Get the diagnostic's named message definitions.
     *
     * @return array<string, string|Message>
     */
    protected function messages(): array
    {
        return [
            'not-cached' => 'No code cache file exists, so nothing can be stale.',
            'outdated'   => Message::make(
                summary: '{count} code cache(s) do not match the code: {problems}',
                remediation: 'Run the cache command named for each file, or `php artisan optimize` to rebuild them all.',
            ),
            'matching' => 'Every code cache file matches what a fresh build gives.',
        ];
    }

    /**
     * Run the diagnostic.
     */
    public function check(): DiagnosticResult
    {
        $isProduction = EnvironmentMode::current()->isProduction();
        $problems = [];
        $found = 0;

        foreach ($this->caches() as $cache) {
            if (!$cache['isRead']) {
                continue;
            }

            if (!is_file($cache['path'])) {
                if ($isProduction) {
                    $problems[] = "{$cache['label']} is missing (run `php artisan {$cache['command']}`).";
                }

                continue;
            }

            $found++;

            if (!$this->isFresh($cache['path'], $cache['isFresh'])) {
                $problems[] = "{$cache['label']} is stale (run `php artisan {$cache['command']}`).";
            }
        }

        if ($problems !== []) {
            return $this->fail('outdated', ['count' => count($problems), 'problems' => implode(' ', $problems)]);
        }

        return $found === 0 ? $this->skip('not-cached') : $this->pass('matching');
    }

    /**
     * The cache files the app reads here, each with the command that rebuilds it and a comparison with a fresh build.
     *
     * @return list<array{label: string, path: string, command: string, isRead: bool, isFresh: callable(mixed): bool}>
     */
    private function caches(): array
    {
        $responseDeclarations = app(ResponseDeclarationRegistry::class);
        $morphMap = app(MorphMapRegistry::class);

        return [
            [
                'label'   => 'bootstrap/cache/morph-map.php',
                'path'    => $this->bootstrapPath('morph-map.php'),
                'command' => 'morph-map:cache',
                'isRead'  => true,
                'isFresh' => fn (mixed $cached): bool => $this->morphMapMatches($morphMap, $cached),
            ],
            [
                'label'   => 'bootstrap/cache/response-declarations.php',
                'path'    => $responseDeclarations->cachePath(),
                'command' => 'response-declarations:cache',
                // the app reads this file only in production, so elsewhere it cannot do harm
                'isRead'  => config('app.env') === 'production',
                'isFresh' => fn (mixed $cached): bool => $cached === $responseDeclarations->build(),
            ],
        ];
    }

    /**
     * Whether the cached content equals a fresh build; a file that cannot be read or built counts as stale.
     *
     * @param  callable(mixed): bool  $isFresh
     */
    private function isFresh(string $path, callable $isFresh): bool
    {
        try {
            return $isFresh(require $path);
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * Every discovered alias must be cached with its class; extra aliases were registered by hand and may stay.
     */
    private function morphMapMatches(MorphMapRegistry $registry, mixed $cached): bool
    {
        if (!is_array($cached)) {
            return false;
        }

        foreach ($registry->build() as $alias => $class) {
            if (($cached[$alias] ?? null) !== $class) {
                return false;
            }
        }

        return true;
    }

    private function bootstrapPath(string $file): string
    {
        return app()->bootstrapPath("cache/{$file}");
    }
}
