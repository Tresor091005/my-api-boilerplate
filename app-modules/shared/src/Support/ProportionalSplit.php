<?php

declare(strict_types=1);

namespace Lahatre\Shared\Support;

use InvalidArgumentException;

/**
 * Takes amounts held for a quantity piece by piece. Once the whole quantity is taken, every amount
 * has been taken exactly once, whatever the pieces were.
 *
 * That holds only while the quantity already taken never goes down. When a piece may be given back
 * (a cancelled return), split what is left instead: the amount left, held for the quantity left,
 * with nothing taken.
 *
 * Amounts are whole minor units and may be negative; quantities are whole numbers of the base unit.
 */
final class ProportionalSplit
{
    /**
     * The piece of one amount: what should be taken once this quantity is out, less what should
     * have been taken before it.
     *
     * @param  int  $held  the quantity the whole amount is held for
     * @param  int  $taken  the quantity already taken
     * @param  int  $taking  the quantity taken now
     *
     * @throws InvalidArgumentException If nothing is taken, or more than what is left.
     */
    public static function piece(int $amount, int $held, int $taken, int $taking): int
    {
        self::assertQuantities($held, $taken, $taking);

        return self::pieceOf($amount, $held, $taken, $taking);
    }

    /**
     * The piece of each part, the parts keeping their keys and whatever else they carry (a family,
     * a code, a reference). A part has either an `amount` or `parts` of its own, split the same way.
     *
     * @param  array<array-key, array<string, mixed>>  $parts
     * @param  int  $held  the quantity the parts are held for
     * @param  int  $taken  the quantity already taken
     * @param  int  $taking  the quantity taken now
     *
     * @throws InvalidArgumentException If nothing is taken, more than what is left, or a part is malformed.
     *
     * @return array<array-key, array<string, mixed>>
     */
    public static function pieces(array $parts, int $held, int $taken, int $taking): array
    {
        self::assertQuantities($held, $taken, $taking);

        return self::piecesOf($parts, $held, $taken, $taking);
    }

    /**
     * The parts left once a piece taken from them is gone.
     *
     * @param  array<array-key, array<string, mixed>>  $parts
     * @param  array<array-key, array<string, mixed>>  $piece  as `pieces` returned it
     * @return array<array-key, array<string, mixed>>
     */
    public static function without(array $parts, array $piece): array
    {
        foreach ($parts as $key => $part) {
            if (array_key_exists('parts', $part)) {
                $parts[$key]['parts'] = self::without($part['parts'], $piece[$key]['parts']);
            } else {
                $parts[$key]['amount'] -= $piece[$key]['amount'];
            }
        }

        return $parts;
    }

    /**
     * @param  array<array-key, mixed>  $parts
     * @return array<array-key, array<string, mixed>>
     */
    private static function piecesOf(array $parts, int $held, int $taken, int $taking): array
    {
        return array_map(function (mixed $part) use ($held, $taken, $taking): array {
            if (!is_array($part) || array_key_exists('amount', $part) === array_key_exists('parts', $part)) {
                throw new InvalidArgumentException('A part must have either an amount or parts of its own.');
            }

            if (array_key_exists('parts', $part)) {
                if (!is_array($part['parts'])) {
                    throw new InvalidArgumentException('The parts of a part must be an array.');
                }

                $part['parts'] = self::piecesOf($part['parts'], $held, $taken, $taking);

                return $part;
            }

            if (!is_int($part['amount'])) {
                throw new InvalidArgumentException('The amount of a part must be a whole number of minor units.');
            }

            $part['amount'] = self::pieceOf($part['amount'], $held, $taken, $taking);

            return $part;
        }, $parts);
    }

    private static function pieceOf(int $amount, int $held, int $taken, int $taking): int
    {
        return self::takenAfter($taken + $taking, $amount, $held) - self::takenAfter($taken, $amount, $held);
    }

    private static function takenAfter(int $quantity, int $amount, int $held): int
    {
        [$quotient, $remainder] = bcdivmod(bcmul((string) $amount, (string) $quantity, 0), (string) $held, 0);

        // BCMath rounds toward zero, the rule toward minus infinity
        return (int) $quotient - (bccomp($remainder, '0', 0) < 0 ? 1 : 0);
    }

    private static function assertQuantities(int $held, int $taken, int $taking): void
    {
        if ($held <= 0 || $taken < 0 || $taken > $held) {
            throw new InvalidArgumentException("The quantity already taken [{$taken}] must be between 0 and a positive quantity held [{$held}].");
        }

        if ($taking <= 0 || $taking > $held - $taken) {
            throw new InvalidArgumentException("The quantity taken now [{$taking}] must be positive and within what is left of [{$held}] after [{$taken}].");
        }
    }
}
