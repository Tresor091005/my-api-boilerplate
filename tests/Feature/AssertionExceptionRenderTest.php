<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Lahatre\Billing\Exceptions\FeatureUnavailableException;
use Lahatre\Inventory\Exceptions\InsufficientStockException;

it('renders module assertion exceptions as standardized json responses', function (): void {
    Route::middleware('api')->get('/_test/assertion-exception', function (): void {
        throw InsufficientStockException::forMovement(
            itemId: 'item-1',
            locationId: 'location-1',
            requested: '20',
            available: '15',
            unitCode: 'PCS',
        );
    })->name('_test.assertion-exception');

    $this->getJson('/_test/assertion-exception')
        ->assertStatus(422)
        ->assertExactJson([
            'message' => 'Insufficient stock for item item-1 at location location-1. Requested: 20 PCS, Available: 15 PCS.',
            'code'    => 'insufficient_stock.for_movement',
            'context' => [
                'shortages' => [[
                    'movement'    => null,
                    'item_id'     => 'item-1',
                    'location_id' => 'location-1',
                    'requested'   => '20',
                    'available'   => '15',
                    'unit_code'   => 'PCS',
                    'blocked'     => false,
                ]],
            ],
        ]);
});

it('renders an unavailable feature as a 403 with its context, even in production', function (): void {
    app()->detectEnvironment(fn (): string => 'production');

    Route::middleware('api')->get('/_test/feature-unavailable', function (): void {
        throw FeatureUnavailableException::limitReached('catalog.stock_locations', 10, 10);
    })->name('_test.feature-unavailable');

    $this->getJson('/_test/feature-unavailable')
        ->assertForbidden()
        ->assertExactJson([
            'message' => __('billing::exceptions.feature_unavailable.limit_reached', ['allowance' => 10]),
            'code'    => 'feature_unavailable.limit_reached',
            'context' => [
                'feature_key'      => 'catalog.stock_locations',
                'allowance'        => 10,
                'current_quantity' => 10,
            ],
        ]);
});

it('renders validation and framework errors with a message and a code only', function (): void {
    config()->set('app.debug', false);
    Route::middleware('api')->get('/_test/validation', fn () => request()->validate(['name' => 'required']))->name('_test.validation');
    Route::middleware('api')->get('/_test/server-error', fn () => throw new RuntimeException('SQL detail'))->name('_test.server-error');

    $this->getJson('/_test/validation')->assertUnprocessable()
        ->assertExactJson(['message' => __('shared::validation.failed'), 'code' => 'validation_failed', 'errors' => ['name' => [__('validation.required', ['attribute' => 'name'])]]]);
    $this->getJson('/v1/auth/me')->assertUnauthorized()
        ->assertExactJson(['message' => __('shared::exceptions.http.unauthenticated'), 'code' => 'unauthenticated']);
    $this->getJson('/_test/missing-route')->assertNotFound()
        ->assertExactJson(['message' => __('shared::exceptions.http.not_found'), 'code' => 'not_found']);
    $this->getJson('/_test/server-error')->assertServerError()
        ->assertExactJson(['message' => __('shared::exceptions.http.server_error'), 'code' => 'server_error']);
});
