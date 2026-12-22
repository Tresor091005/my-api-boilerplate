<?php

declare(strict_types=1);

use Rector\CodeQuality\Rector\Identical\FlipTypeControlToUseExclusiveTypeRector;
use Rector\Config\RectorConfig;
use Rector\Set\ValueObject\SetList;
use Rector\TypeDeclaration\Rector\Class_\ReturnTypeFromStrictTernaryRector;
use Rector\TypeDeclaration\Rector\ClassMethod\BoolReturnTypeFromBooleanStrictReturnsRector;
use Rector\TypeDeclaration\Rector\ClassMethod\ReturnTypeFromReturnDirectArrayRector;
use Rector\TypeDeclaration\Rector\ClassMethod\StringReturnTypeFromStrictStringReturnsRector;
use RectorLaravel\Rector\ClassMethod\ScopeNamedClassMethodToScopeAttributedClassMethodRector;
use RectorLaravel\Set\LaravelSetList;

return RectorConfig::configure()
    ->withPaths([
        __DIR__.'/app',
        __DIR__.'/app-modules',
        __DIR__.'/packages',
        __DIR__.'/config',
        __DIR__.'/routes',
        __DIR__.'/tests',
    ])
    ->withSkip([
        __DIR__.'/bootstrap',
        __DIR__.'/storage',
        __DIR__.'/vendor',
        __DIR__.'/node_modules',
        // Skip instanceof transformations for nullable strict return types.
        FlipTypeControlToUseExclusiveTypeRector::class,
        // Local scopes stay scopeName() methods, the form the model stub uses.
        ScopeNamedClassMethodToScopeAttributedClassMethodRector::class,
        // These override untyped Eloquent methods that HasUuids and HasUlids redeclare in subclasses.
        BoolReturnTypeFromBooleanStrictReturnsRector::class  => [__DIR__.'/packages/sentinel/src/Traits/UsesConfiguredKey.php'],
        ReturnTypeFromReturnDirectArrayRector::class         => [__DIR__.'/packages/sentinel/src/Traits/UsesConfiguredKey.php'],
        ReturnTypeFromStrictTernaryRector::class             => [__DIR__.'/packages/sentinel/src/Traits/UsesConfiguredKey.php'],
        StringReturnTypeFromStrictStringReturnsRector::class => [__DIR__.'/packages/sentinel/src/Traits/UsesConfiguredKey.php'],
    ])
    ->withPhpSets(
        php84: true,
    )
    ->withPreparedSets(
        codeQuality: true,
        typeDeclarations: true,
    )
    ->withSets([
        SetList::TYPE_DECLARATION,
        LaravelSetList::LARAVEL_120,
        // LaravelSetList::LARAVEL_IF_HELPERS,
    ])
    ->withImportNames(
        importNames: true,
        importDocBlockNames: true,
        importShortClasses: false,
        removeUnusedImports: true
    );
