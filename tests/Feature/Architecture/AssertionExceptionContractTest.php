<?php

declare(strict_types=1);

use Lahatre\Shared\Exceptions\AssertionException;
use Symfony\Component\Finder\Finder;

it('ensures all concrete module exceptions extend AssertionException', function (): void {
    $finder = new Finder;
    $finder
        ->files()
        ->in(base_path('app-modules'))
        ->path('#/src/Exceptions/#')
        ->name('*.php');

    $failures = [];

    foreach ($finder as $file) {
        if ($file->getRealPath() === base_path('app-modules/shared/src/Exceptions/AssertionException.php')) {
            continue;
        }

        $className = resolveFullyQualifiedClassName($file);

        if ($className === null || !class_exists($className)) {
            $failures[] = "Could not resolve exception class from '{$file->getRelativePathname()}'.";
            continue;
        }

        $reflection = new ReflectionClass($className);

        if ($reflection->isAbstract()) {
            continue;
        }

        if (!$reflection->isSubclassOf(AssertionException::class)) {
            $failures[] = "Exception '{$className}' in '{$file->getRelativePathname()}' must extend '".AssertionException::class."'.";
        }
    }

    if ($failures !== []) {
        $this->fail("Assertion Exception Contract Failures:\n\n".implode("\n", $failures));
    }

    expect(true)->toBeTrue();
});

it('answers a unique and recorded code for every business refusal', function (): void {
    $finder = (new Finder)->files()->in(base_path('app-modules'))->path('#/src/Exceptions/#')->name('*.php');
    $codes = [];

    foreach ($finder as $file) {
        $className = resolveFullyQualifiedClassName($file);

        if ($className === null || !is_subclass_of($className, AssertionException::class) || (new ReflectionClass($className))->isAbstract()) {
            continue;
        }

        // A factory returns the exception; a nullable one only converts another error and delegates.
        $factories = array_filter(
            (new ReflectionClass($className))->getMethods(ReflectionMethod::IS_PUBLIC | ReflectionMethod::IS_STATIC),
            fn (ReflectionMethod $method): bool => $method->getDeclaringClass()->getName() !== AssertionException::class
                && $method->getReturnType() instanceof ReflectionNamedType
                && !$method->getReturnType()->allowsNull()
                && in_array($method->getReturnType()->getName(), ['self', 'static', $className], true),
        );

        foreach ($factories === [] ? [null] : $factories as $factory) {
            $codes[] = AssertionException::codeFor($className, $factory?->getName());
        }
    }

    sort($codes);

    expect(array_unique($codes))->toBe($codes, 'Two business refusals answer the same code.')
        ->and($codes)->toBe(require base_path('tests/Fixtures/error-codes.php'), 'A code changed: update tests/Fixtures/error-codes.php if the API change is intended.');
});
