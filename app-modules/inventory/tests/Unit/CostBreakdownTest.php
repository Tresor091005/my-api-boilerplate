<?php

declare(strict_types=1);

use Lahatre\Inventory\Services\CostBreakdown;

it('counts every part but a recoverable tax, whatever its depth', function (): void {
    $parts = [
        ['family' => 'charge', 'amount' => 5],
        ['item_id' => 'box', 'quantity' => 1, 'parts' => [
            ['family' => 'base', 'amount' => 100],
            ['item_id' => 'yoghurt', 'quantity' => 2, 'parts' => [
                ['family' => 'non_recoverable_tax', 'amount' => 30],
                ['family' => 'recoverable_tax', 'amount' => 18],
            ]],
        ]],
    ];

    expect(CostBreakdown::isValid($parts))->toBeTrue()
        ->and(CostBreakdown::cost($parts))->toBe(135);
});

it('refuses a breakdown it could not read later', function (mixed $parts): void {
    expect(CostBreakdown::isValid($parts))->toBeFalse()
        ->and(CostBreakdown::isValid([['item_id' => 'yoghurt', 'quantity' => 2, 'parts' => $parts]]))->toBeFalse();
})->with([
    'nothing'                        => [[]],
    'not a list'                     => [['base' => ['family' => 'base', 'amount' => 10]]],
    'text'                           => ['base'],
    'a part that is not one'         => [[10]],
    'an unknown family'              => [[['family' => 'discount', 'amount' => 10]]],
    'no family'                      => [[['amount' => 10]]],
    'no amount'                      => [[['family' => 'base']]],
    'an amount in decimal'           => [[['family' => 'base', 'amount' => 10.5]]],
    'an amount in text'              => [[['family' => 'base', 'amount' => '10']]],
    'a negative amount'              => [[['family' => 'base', 'amount' => -1]]],
    'a code that is not text'        => [[['family' => 'base', 'amount' => 10, 'code' => 12]]],
    'a reference that is not text'   => [[['family' => 'base', 'amount' => 10, 'reference' => ['id' => 1]]]],
    'an amount and parts'            => [[['item_id' => 'x', 'quantity' => 1, 'amount' => 10, 'parts' => [['family' => 'base', 'amount' => 10]]]]],
    'a component without its item'   => [[['quantity' => 1, 'parts' => [['family' => 'base', 'amount' => 10]]]]],
    'a component without a quantity' => [[['item_id' => 'x', 'parts' => [['family' => 'base', 'amount' => 10]]]]],
    'a component of zero'            => [[['item_id' => 'x', 'quantity' => 0, 'parts' => [['family' => 'base', 'amount' => 10]]]]],
    'one good part and one bad'      => [[['family' => 'base', 'amount' => 10], ['family' => 'base']]],
]);

it('adds up the parts of several lots that are the same thing', function (): void {
    expect(CostBreakdown::merge([
        ['family' => 'base', 'amount' => 100],
        ['family' => 'charge', 'code' => 'transport', 'amount' => 5],
        ['item_id' => 'yoghurt', 'quantity' => 2, 'parts' => [['family' => 'base', 'amount' => 1]]],
        ['family' => 'charge', 'code' => 'storage', 'amount' => 3],
        ['family' => 'base', 'code' => null, 'amount' => 20],
        ['family' => 'charge', 'code' => 'transport', 'amount' => 7],
        ['family' => 'charge', 'code' => 'transport', 'reference' => 'invoice-2', 'amount' => 9],
    ]))->toBe([
        ['family' => 'base', 'amount' => 120],
        ['family' => 'charge', 'code' => 'transport', 'amount' => 12],
        ['item_id' => 'yoghurt', 'quantity' => 2, 'parts' => [['family' => 'base', 'amount' => 1]]],
        ['family' => 'charge', 'code' => 'storage', 'amount' => 3],
        ['family' => 'charge', 'code' => 'transport', 'reference' => 'invoice-2', 'amount' => 9],
    ]);
});

it('shares a converted cost between its parts, a free one included', function (): void {
    $parts = [
        ['family' => 'charge', 'amount' => 0],
        ['item_id' => 'yoghurt', 'quantity' => 2, 'parts' => [['family' => 'base', 'amount' => 1], ['family' => 'recoverable_tax', 'amount' => 9]]],
        ['family' => 'base', 'amount' => 2],
    ];

    expect(CostBreakdown::convert($parts, cost: 3, convertedCost: 1000, convert: fn (int $amount): int => $amount * 333))->toBe([
        ['family' => 'charge', 'amount' => 0],
        ['item_id' => 'yoghurt', 'quantity' => 2, 'parts' => [['family' => 'base', 'amount' => 333], ['family' => 'recoverable_tax', 'amount' => 2997]]],
        ['family' => 'base', 'amount' => 667],
    ])->and(CostBreakdown::convert(CostBreakdown::base(0), cost: 0, convertedCost: 0, convert: fn (int $amount): int => $amount))->toBe(CostBreakdown::base(0));
});
