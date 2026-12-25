<?php

declare(strict_types=1);

use Lahatre\Shared\Support\ProportionalSplit;

/** @return list<list<int>> every way of cutting the quantity into ordered pieces */
function waysOfCutting(int $quantity): array
{
    if ($quantity === 0) {
        return [[]];
    }

    $ways = [];
    foreach (range(1, $quantity) as $first) {
        foreach (waysOfCutting($quantity - $first) as $rest) {
            $ways[] = [$first, ...$rest];
        }
    }

    return $ways;
}

/** @return list<int> the pieces of an amount taken one unit at a time */
function unitPieces(int $amount, int $held): array
{
    return array_map(fn (int $taken): int => ProportionalSplit::piece($amount, $held, $taken, 1), range(0, $held - 1));
}

it('takes each exit of a lot its piece of every part, the parts keeping what they carry', function (int $taken, int $taking, array $amounts): void {
    $lot = [
        ['family' => 'base', 'amount' => 1003],
        ['family' => 'charge', 'code' => 'transport', 'amount' => 57],
        ['family' => 'non_recoverable_tax', 'code' => 'AIB', 'amount' => 143, 'reference' => 'tax-1'],
    ];

    expect(ProportionalSplit::pieces($lot, held: 10, taken: $taken, taking: $taking))->toBe([
        ['family' => 'base', 'amount' => $amounts[0]],
        ['family' => 'charge', 'code' => 'transport', 'amount' => $amounts[1]],
        ['family' => 'non_recoverable_tax', 'code' => 'AIB', 'amount' => $amounts[2], 'reference' => 'tax-1'],
    ]);
})->with([
    'a first sale of 3' => [0, 3, [300, 17, 42]],
    'a transfer of 4'   => [3, 4, [402, 22, 58]],
    'a last sale of 3'  => [7, 3, [301, 18, 43]],
    'all at once'       => [0, 10, [1003, 57, 143]],
]);

it('undoes an exit bit by bit up to exactly what had left', function (): void {
    $exit = ['base' => ['amount' => 300], 'transport' => ['amount' => 17], 'tax' => ['amount' => 42]];

    expect(ProportionalSplit::pieces($exit, held: 3, taken: 0, taking: 1))
        ->toBe(['base' => ['amount' => 100], 'transport' => ['amount' => 5], 'tax' => ['amount' => 14]])
        ->and(ProportionalSplit::pieces($exit, held: 3, taken: 1, taking: 2))
        ->toBe(['base' => ['amount' => 200], 'transport' => ['amount' => 12], 'tax' => ['amount' => 28]]);
});

it('adds up to the amount whatever the pieces, none a whole minor unit away from its exact share', function (int $amount): void {
    $failures = [];

    foreach (range(1, 12) as $held) {
        foreach (waysOfCutting($held) as $way) {
            $taken = 0;
            $sum = 0;

            foreach ($way as $taking) {
                $piece = ProportionalSplit::piece($amount, $held, $taken, $taking);
                $taken += $taking;
                $sum += $piece;

                if (abs($piece * $held - $amount * $taking) >= $held || $sum !== ProportionalSplit::piece($amount, $held, 0, $taken)) {
                    $failures[] = "{$amount} over {$held}, cut ".implode('+', $way).", after {$taken}";
                }
            }

            if ($sum !== $amount) {
                $failures[] = "{$amount} over {$held}, cut ".implode('+', $way).": {$sum}";
            }
        }
    }

    expect($failures)->toBe([]);
})->with([1003, 57, 2, 1, 0, -1, -7, -1003]);

it('spreads what does not divide over the units instead of leaving it to one of them', function (int $amount, int $held, array $pieces): void {
    expect(unitPieces($amount, $held))->toBe($pieces);
})->with([
    'an amount smaller than the quantity'              => [2, 10, [0, 0, 0, 0, 1, 0, 0, 0, 0, 1]],
    'an amount that does not divide'                   => [57, 10, [5, 6, 6, 5, 6, 6, 5, 6, 6, 6]],
    'a negative amount, floored toward minus infinity' => [-7, 3, [-3, -2, -2]],
    'nothing'                                          => [0, 3, [0, 0, 0]],
    'a single unit'                                    => [1003, 1, [1003]],
]);

it('splits the parts of a part by the same rule', function (): void {
    $bundles = [
        ['component' => 'yoghurt', 'parts' => [
            ['family' => 'base', 'amount' => 803],
            ['family' => 'charge', 'amount' => 46],
            ['family' => 'non_recoverable_tax', 'amount' => 115],
        ]],
        ['component' => 'box', 'parts' => [
            ['component' => 'sugar', 'parts' => [['family' => 'base', 'amount' => 52]]],
            ['component' => 'ribbon', 'parts' => []],
        ]],
    ];

    expect(ProportionalSplit::pieces($bundles, held: 5, taken: 1, taking: 2))->toBe([
        ['component' => 'yoghurt', 'parts' => [
            ['family' => 'base', 'amount' => 321],
            ['family' => 'charge', 'amount' => 18],
            ['family' => 'non_recoverable_tax', 'amount' => 46],
        ]],
        ['component' => 'box', 'parts' => [
            ['component' => 'sugar', 'parts' => [['family' => 'base', 'amount' => 21]]],
            ['component' => 'ribbon', 'parts' => []],
        ]],
    ])->and(ProportionalSplit::pieces($bundles, held: 5, taken: 0, taking: 5))->toBe($bundles);
});

it('splits every kind of amount within parts as it does alone, nested keys kept', function (): void {
    $parts = ['line' => ['parts' => [
        'tax'      => ['amount' => 2],
        'discount' => ['amount' => -7],
        'base'     => ['amount' => PHP_INT_MAX],
    ]]];

    expect(ProportionalSplit::pieces($parts, held: 3, taken: 0, taking: 1))->toBe(['line' => ['parts' => [
        'tax'      => ['amount' => 0],
        'discount' => ['amount' => -3],
        'base'     => ['amount' => intdiv(PHP_INT_MAX, 3)],
    ]]]);
});

it('adds up after a piece was given back when what is left is split', function (): void {
    $first = ProportionalSplit::piece(17, held: 3, taken: 0, taking: 1);
    $second = ProportionalSplit::piece(17 - $first, held: 2, taken: 0, taking: 2);
    $firstAgain = ProportionalSplit::piece(17 - $second, held: 1, taken: 0, taking: 1);

    expect([$first, $second, $firstAgain])->toBe([5, 12, 5])
        ->and($second + $firstAgain)->toBe(17);
});

it('leaves the parts of a lot less the pieces that went, nested ones too, down to nothing', function (): void {
    $lot = [
        ['family' => 'base', 'amount' => 100],
        ['item_id' => 'rice', 'parts' => [['family' => 'base', 'amount' => 50], ['family' => 'charge', 'code' => 'transport', 'amount' => -7]]],
    ];

    $first = ProportionalSplit::pieces($lot, held: 3, taken: 0, taking: 1);
    $left = ProportionalSplit::without($lot, $first);
    $rest = ProportionalSplit::pieces($left, held: 2, taken: 0, taking: 2);

    expect($left)->toBe([
        ['family' => 'base', 'amount' => 67],
        ['item_id' => 'rice', 'parts' => [['family' => 'base', 'amount' => 34], ['family' => 'charge', 'code' => 'transport', 'amount' => -4]]],
    ])
        ->and($rest)->toBe($left)
        ->and(ProportionalSplit::without($left, $rest))->toBe([
            ['family' => 'base', 'amount' => 0],
            ['item_id' => 'rice', 'parts' => [['family' => 'base', 'amount' => 0], ['family' => 'charge', 'code' => 'transport', 'amount' => 0]]],
        ]);
});

it('splits by weights when the quantities stand for them', function (): void {
    expect(ProportionalSplit::piece(600, held: 696, taken: 0, taking: 660))->toBe(568)
        ->and(ProportionalSplit::piece(600, held: 696, taken: 660, taking: 36))->toBe(32);
});

it('stays exact when the products exceed 64 bits', function (int $amount, int $held, int $taken, int $taking, int $piece): void {
    expect(ProportionalSplit::piece($amount, $held, $taken, $taking))->toBe($piece);
})->with([
    'a large lot'          => [999_999_999_989, 1_000_000_000_000_037, 333_333_333_333_333, 250_000_000_000_001, 249_999_999_997],
    'a large discount'     => [-999_999_999_989, 1_000_000_000_000_037, 333_333_333_333_333, 250_000_000_000_001, -249_999_999_997],
    'the largest integers' => [PHP_INT_MAX, PHP_INT_MAX - 1, 1, intdiv(PHP_INT_MAX, 3), 3_074_457_345_618_258_602],
    'the smallest, whole'  => [PHP_INT_MIN, PHP_INT_MAX, 0, PHP_INT_MAX, PHP_INT_MIN],
    'the smallest, partly' => [PHP_INT_MIN, PHP_INT_MAX, 5, intdiv(PHP_INT_MAX, 7), -1_317_624_576_693_539_401],
]);

it('refuses a quantity that cannot be taken', function (int $held, int $taken, int $taking): void {
    expect(fn (): int => ProportionalSplit::piece(100, $held, $taken, $taking))->toThrow(InvalidArgumentException::class, 'The quantity')
        ->and(fn (): array => ProportionalSplit::pieces([], $held, $taken, $taking))->toThrow(InvalidArgumentException::class, 'The quantity');
})->with([
    'nothing taken now'          => [10, 0, 0],
    'less than nothing'          => [10, 5, -1],
    'more than what is held'     => [10, 0, 11],
    'more than what is left'     => [10, 7, 4],
    'anything once all is taken' => [10, 10, 1],
    'more taken than held'       => [10, 11, 1],
    'less than nothing before'   => [10, -1, 1],
    'nothing held'               => [0, 0, 1],
    'a sum beyond 64 bits'       => [PHP_INT_MAX, 2, PHP_INT_MAX],
]);

it('refuses a part without exactly one of an amount and parts', function (mixed $part): void {
    expect(fn (): array => ProportionalSplit::pieces([$part], held: 10, taken: 0, taking: 1))->toThrow(InvalidArgumentException::class)
        ->and(fn (): array => ProportionalSplit::pieces([['parts' => [$part]]], held: 10, taken: 0, taking: 1))->toThrow(InvalidArgumentException::class);
})->with([
    'neither'              => [['family' => 'base']],
    'both'                 => [['amount' => 10, 'parts' => []]],
    'an amount in decimal' => [['amount' => 10.5]],
    'an amount in text'    => [['amount' => '10']],
    'no amount'            => [['amount' => null]],
    'parts that are not'   => [['parts' => 10]],
    'not a part'           => [10],
]);
