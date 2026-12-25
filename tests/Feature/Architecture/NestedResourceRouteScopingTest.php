<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;

it('classifies every route with multiple implicit bindings', function (): void {
    $expectedScopedRoutes = [
        'lahatre.catalog.products.variants.show'            => 'variant',
        'lahatre.catalog.products.variants.update'          => 'variant',
        'lahatre.catalog.products.variants.destroy'         => 'variant',
        'lahatre.catalog.products.files.content'            => 'attachment',
        'lahatre.catalog.services.files.content'            => 'attachment',
        'lahatre.customer.customers.files.content'          => 'attachment',
        'lahatre.catalog.options.values.show'               => 'value',
        'lahatre.catalog.options.values.update'             => 'value',
        'lahatre.catalog.options.values.destroy'            => 'value',
        'lahatre.catalog.bundles.items.update'              => 'item',
        'lahatre.catalog.items.prices.update'               => 'price',
        'lahatre.catalog.bundles.stock-operations.show'     => 'stockOperation',
        'lahatre.catalog.bundles.stock-operations.complete' => 'stockOperation',
        'lahatre.customer.customers.addresses.update'       => 'address',
        'lahatre.customer.customers.contacts.update'        => 'contact',
        'lahatre.sale.sales.fulfillments.show'              => 'fulfillment',
        'lahatre.sale.sales.fulfillments.update'            => 'fulfillment',
        'lahatre.sale.sales.fulfillments.destroy'           => 'fulfillment',
        'lahatre.sale.sales.fulfillments.ready'             => 'fulfillment',
        'lahatre.sale.sales.fulfillments.unready'           => 'fulfillment',
        'lahatre.sale.sales.fulfillments.complete'          => 'fulfillment',
        'lahatre.sale.sales.fulfillments.cancel'            => 'fulfillment',
        'lahatre.sale.sales.returns.show'                   => 'return',
        'lahatre.sale.sales.returns.update'                 => 'return',
        'lahatre.sale.sales.returns.destroy'                => 'return',
        'lahatre.sale.sales.returns.complete'               => 'return',
        'lahatre.sale.sales.returns.cancel'                 => 'return',
    ];

    /** Parameters resolved on their own, their relationship checked by a service instead of a child binding. */
    /** @var list<string> $expectedIndependentRoutes */
    $expectedIndependentRoutes = [];

    $multiBindingRoutes = collect(Route::getRoutes()->getRoutes())
        ->filter(fn ($route): bool => count($route->parameterNames()) > 1)
        ->keyBy(fn ($route): string => (string) $route->getName());

    expect($multiBindingRoutes->keys()->all())
        ->toEqualCanonicalizing([
            ...array_keys($expectedScopedRoutes),
            ...$expectedIndependentRoutes,
        ]);

    foreach ($expectedScopedRoutes as $routeName => $childParameter) {
        $route = Route::getRoutes()->getByName($routeName);

        expect($route)->not->toBeNull("Route '{$routeName}' should exist.");
        expect($route->parameterNames())->toContain($childParameter);
        expect(
            $route->enforcesScopedBindings() || array_key_exists($childParameter, $route->bindingFields())
        )->toBeTrue("Route '{$routeName}' must enforce scoped bindings for '{$childParameter}'.");
    }

    foreach ($expectedIndependentRoutes as $routeName) {
        expect($multiBindingRoutes)->toHaveKey($routeName);
    }
});
