<?php

declare(strict_types=1);

use Illuminate\Support\Str;
use Lahatre\Library\Services\AttachmentService;
use Symfony\Component\Finder\Finder;

/**
 * Get all available module names.
 *
 * @return array<int, string>
 */
function getModuleNames(): array
{
    $modulesDir = base_path('app-modules');
    $modules = [];

    if (is_dir($modulesDir)) {
        $finder = new Finder;
        $finder->directories()->in($modulesDir)->depth(0);
        foreach ($finder as $dir) {
            $modules[] = strtolower($dir->getBasename());
        }
    }

    return $modules;
}

/**
 * Find cross-module dependency violations.
 */
function checkModuleDependencies(string $module, array $allModules, array $allowedDependencies): array
{
    $modulePath = base_path("app-modules/{$module}");

    if (!is_dir($modulePath)) {
        return [];
    }

    $prohibitedModules = array_diff($allModules, [$module], $allowedDependencies);
    $prohibitedNamespaces = array_map(fn ($m): string => 'Lahatre\\'.Str::studly($m), $prohibitedModules);

    $finder = new Finder;
    $sourcePath = $modulePath.'/src';
    if (!is_dir($sourcePath)) {
        return [];
    }

    $finder->files()->in($sourcePath)->name('*.php');

    $failures = [];

    foreach ($finder as $file) {
        // GLOBAL EXCEPTION: The shared helpers file is allowed to touch everything for convenience
        if ($module === 'shared' && $file->getFilename() === 'helpers.php') {
            continue;
        }

        // Skip discovery files
        if (Str::contains($file->getRelativePathname(), ['MorphMapRegistry.php', 'ModelFinder.php'])) {
            continue;
        }

        try {
            $content = $file->getContents();
        } catch (RuntimeException) {
            continue;
        }
        $lines = explode("\n", $content);

        foreach ($lines as $index => $line) {
            foreach ($prohibitedNamespaces as $prohibited) {
                // Regex to match the namespace usage strictly
                if (preg_match('/(?<![a-zA-Z0-9_\\\])'.preg_quote($prohibited, '/').'(?![a-zA-Z0-9_])/', $line)) {
                    $lineNumber = $index + 1;
                    $failures[] = "[{$module}] file '{$file->getRelativePathname()}:{$lineNumber}' imports forbidden namespace '{$prohibited}'.";
                }
            }
        }
    }

    return $failures;
}

it('enforces modular architecture and prohibits cross-dependencies', function (): void {
    $modules = getModuleNames();

    /**
     * Define the dependency graph here.
     * Each module can ONLY depend on the modules listed in its array.
     */
    $dependencyMap = [
        'shared'        => [],
        'master'        => ['shared'],
        'billing'       => ['shared', 'master'],
        'organization'  => ['shared', 'master'],
        'import-export' => ['shared', 'organization', 'iam'],
        'inventory'     => ['shared', 'master', 'organization'],
        'library'       => ['shared', 'organization', 'billing'],
        'iam'           => ['shared', 'master', 'organization', 'billing'],
        'catalog'       => ['shared', 'master', 'organization', 'inventory', 'library', 'billing', 'tax'],
        'customer'      => ['shared', 'master', 'organization', 'library', 'catalog', 'import-export'],
        'tax'           => ['shared', 'master', 'organization'],
        'sale'          => ['shared', 'master', 'organization', 'inventory', 'catalog', 'customer', 'tax'],
    ];

    $failures = [];

    foreach ($modules as $module) {
        $allowed = $dependencyMap[$module] ?? [];
        $moduleFailures = checkModuleDependencies($module, $modules, $allowed);
        $failures = array_merge($failures, $moduleFailures);
    }

    if ($failures !== []) {
        $this->fail("Modular Dependency Failures (Cross-module imports detected):\n\n".implode("\n", array_unique($failures)));
    }

    expect(true)->toBeTrue();
});

it('keeps HTTP resources out of module services', function (): void {
    $failures = [];

    foreach (getModuleNames() as $module) {
        $servicesPath = base_path("app-modules/{$module}/src/Services");

        if (!is_dir($servicesPath)) {
            continue;
        }

        $finder = new Finder;
        $finder->files()->in($servicesPath)->name('*.php');

        foreach ($finder as $file) {
            try {
                $content = $file->getContents();
            } catch (RuntimeException) {
                continue;
            }

            if (Str::contains($content, 'Http\\Resources\\')) {
                $failures[] = "[{$module}] service '{$file->getRelativePathname()}' imports HTTP resources.";
            }
        }
    }

    if ($failures !== []) {
        $this->fail("HTTP Resource Dependency Failures:\n\n".implode("\n", array_unique($failures)));
    }

    expect(true)->toBeTrue();
});

it('keeps Library attachment internals behind its public contract', function (): void {
    $failures = [];

    foreach (['catalog', 'customer'] as $module) {
        $finder = new Finder;
        $finder->files()->in(base_path("app-modules/{$module}/src"))->name('*.php');

        foreach ($finder as $file) {
            if (Str::contains($file->getContents(), AttachmentService::class)) {
                $failures[] = "{$module}/{$file->getRelativePathname()}";
            }
        }
    }

    expect($failures)->toBe([]);
});

it('ensures modules do not depend on the main App namespace (except Models)', function (): void {
    $modules = getModuleNames();
    $failures = [];

    foreach ($modules as $module) {
        $modulePath = base_path("app-modules/{$module}");
        if (!is_dir($modulePath)) {
            continue;
        }

        $finder = new Finder;
        $finder->files()->in($modulePath)->name('*.php');

        foreach ($finder as $file) {
            if (Str::contains($file->getRelativePathname(), ['MorphMapRegistry.php', 'ModelFinder.php'])) {
                continue;
            }

            try {
                $content = $file->getContents();
            } catch (RuntimeException) {
                continue;
            }
            $lines = explode("\n", $content);

            foreach ($lines as $index => $line) {
                if (Str::contains($line, 'App\\') && !Str::contains($line, 'App\\Models\\')) {
                    $lineNumber = $index + 1;
                    $failures[] = "[{$module}] file '{$file->getRelativePathname()}:{$lineNumber}' imports core 'App' namespace (outside Models).";
                }
            }
        }
    }

    if ($failures !== []) {
        $this->fail("Core Dependency Failures (Modules should not depend on main App logic):\n\n".implode("\n", array_unique($failures)));
    }

    expect(true)->toBeTrue();
});
