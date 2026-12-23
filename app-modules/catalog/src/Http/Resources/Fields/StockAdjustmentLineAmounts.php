<?php

declare(strict_types=1);

namespace Lahatre\Catalog\Http\Resources\Fields;

use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Lahatre\Catalog\Models\StockAdjustmentLine;
use Lahatre\Master\Contracts\MasterInterface;
use Lahatre\ResponseSelection\BuiltValues;
use Lahatre\ResponseSelection\FieldComputer;
use Lahatre\Shared\Support\Decimal;

/**
 * Shows the quantities of a line, stored in base units, in its display unit, and its cost, stored
 * in minor units, in its currency. Quantities are decimals: what was on hand may not be whole in
 * the unit the user chose.
 */
final readonly class StockAdjustmentLineAmounts implements FieldComputer
{
    public function __construct(private MasterInterface $master) {}

    public function compute(Collection $models, array $fields, BuiltValues $built): array
    {
        return $models->mapWithKeys(fn (Model $line): array => [
            $line->getKey() => $line instanceof StockAdjustmentLine ? $this->amounts($line, $fields) : [],
        ])->all();
    }

    /**
     * @param  list<string>  $fields
     * @return array<string, string>
     */
    private function amounts(StockAdjustmentLine $line, array $fields): array
    {
        $amounts = [];
        foreach ($fields as $field) {
            $amounts[$field] = match ($field) {
                'quantity_change' => $this->inDisplayUnit($line, $line->quantity_after - $line->quantity_before),
                'cost'            => $this->master->fromMinor((string) $line->cost, $line->currency_code),
                default           => $this->inDisplayUnit($line, (int) $line->getAttribute($field)),
            };
        }

        return $amounts;
    }

    private function inDisplayUnit(StockAdjustmentLine $line, int $quantity): string
    {
        return Decimal::normalize($this->master->convertUnitFromBase((string) $quantity, $line->display_unit_code)['amount']);
    }
}
