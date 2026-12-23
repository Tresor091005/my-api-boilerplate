<?php

declare(strict_types=1);

namespace Lahatre\Inventory\Services;

use Closure;
use Lahatre\Inventory\Enums\CostFamily;
use Lahatre\Shared\Support\ProportionalSplit;

/**
 * What the cost of a lot is made of, in minor units for the whole lot: a list of parts, each either
 * an amount of a family (`family`, `amount`, optional `code` and `reference`) or a component, an item
 * and how many of it go into one unit of the lot (`item_id`, `quantity`), with parts of its own.
 */
final class CostBreakdown
{
    /**
     * The breakdown of a cost nothing more is known about.
     *
     * @return list<array<string, mixed>>
     */
    public static function base(int $cost): array
    {
        return [['family' => CostFamily::Base->value, 'amount' => $cost]];
    }

    /**
     * Whether the parts can be kept on a lot: a list, never empty, of amounts and components.
     */
    public static function isValid(mixed $parts): bool
    {
        return is_array($parts)
            && $parts !== []
            && array_is_list($parts)
            && array_all($parts, fn (mixed $part): bool => self::isAmount($part) || self::isComponent($part));
    }

    /**
     * The sum of the parts that are a cost.
     *
     * @param  array<array-key, array<string, mixed>>  $parts
     */
    public static function cost(array $parts): int
    {
        $cost = 0;

        foreach ($parts as $part) {
            if (isset($part['parts'])) {
                $cost += self::cost($part['parts']);
            } elseif (self::isCounted($part)) {
                $cost += $part['amount'];
            }
        }

        return $cost;
    }

    /**
     * The parts taken from several lots as one list: amounts of the same family, code and reference
     * are added up, components are kept as they are.
     *
     * @param  array<array-key, array<string, mixed>>  $parts
     * @return list<array<string, mixed>>
     */
    public static function merge(array $parts): array
    {
        $merged = [];

        foreach ($parts as $part) {
            if (isset($part['parts'])) {
                $merged[] = $part;

                continue;
            }

            $key = json_encode([$part['family'], $part['code'] ?? null, $part['reference'] ?? null], JSON_THROW_ON_ERROR);

            if (isset($merged[$key])) {
                $merged[$key]['amount'] += $part['amount'];
            } else {
                $merged[$key] = $part;
            }
        }

        return array_values($merged);
    }

    /**
     * The breakdown once its cost is converted into another currency: the counted parts share the
     * converted cost exactly, in their order; a part that is not a cost is converted on its own.
     *
     * @param  array<array-key, array<string, mixed>>  $parts
     * @param  int  $cost  the cost of these parts
     * @param  Closure(int): int  $convert
     * @return array<array-key, array<string, mixed>>
     */
    public static function convert(array $parts, int $cost, int $convertedCost, Closure $convert): array
    {
        $shared = 0;

        return self::convertParts($parts, function (array $part) use (&$shared, $cost, $convertedCost, $convert): int {
            if (!self::isCounted($part)) {
                return $convert($part['amount']);
            }

            if ($part['amount'] === 0) {
                return 0;
            }

            $share = ProportionalSplit::piece($convertedCost, held: $cost, taken: $shared, taking: $part['amount']);
            $shared += $part['amount'];

            return $share;
        });
    }

    /**
     * @param  array<array-key, array<string, mixed>>  $parts
     * @param  Closure(array<string, mixed>): int  $amount
     * @return array<array-key, array<string, mixed>>
     */
    private static function convertParts(array $parts, Closure $amount): array
    {
        foreach ($parts as $key => $part) {
            isset($part['parts'])
                ? $parts[$key]['parts'] = self::convertParts($part['parts'], $amount)
                : $parts[$key]['amount'] = $amount($part);
        }

        return $parts;
    }

    /** An amount of a family, such as 57 of transport. */
    private static function isAmount(mixed $part): bool
    {
        return is_array($part)
            && !array_key_exists('parts', $part)
            && is_int($part['amount'] ?? null)
            && $part['amount'] >= 0
            && is_string($part['family'] ?? null)
            && CostFamily::tryFrom($part['family']) !== null
            // both optional
            && is_string($part['code'] ?? '')
            && is_string($part['reference'] ?? '');
    }

    /** An item of a bundle, such as 2 yoghurts per bundle, with the parts of its own cost. */
    private static function isComponent(mixed $part): bool
    {
        return is_array($part)
            && !array_key_exists('amount', $part)
            && is_string($part['item_id'] ?? null)
            && is_int($part['quantity'] ?? null)
            && $part['quantity'] > 0
            && self::isValid($part['parts'] ?? null);
    }

    /** @param array<string, mixed> $part */
    private static function isCounted(array $part): bool
    {
        return CostFamily::from($part['family'])->isCounted();
    }
}
