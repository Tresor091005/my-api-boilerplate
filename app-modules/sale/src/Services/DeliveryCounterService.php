<?php

declare(strict_types=1);

namespace Lahatre\Sale\Services;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Lahatre\Sale\Models\Sale;
use Lahatre\Sale\Models\SaleLine;

/**
 * Counts what each line of a sale and each of its sources delivered, and whether everything was.
 * Assumes the caller's transaction and its lock on the sale.
 */
final readonly class DeliveryCounterService
{
    /**
     * Raises what each sale line and each of its sources delivered, and the quantity of each source
     * too when it records only what left; the source of a new warehouse is created.
     *
     * @param  list<array{sale_line_id: string, stock_location_id: string|null, quantity: int}>  $rows
     */
    public function count(Sale $sale, array $rows, bool $raisesSources, string $organizationId): void
    {
        $rows = collect($rows);
        $this->addToLines($sale, $rows->groupBy('sale_line_id')->map(fn (Collection $rows): int => (int) $rows->sum('quantity')), $organizationId);
        $this->raiseSources($rows->whereNotNull('stock_location_id'), $raisesSources, $organizationId);
        $this->refreshFullyDelivered($sale, $organizationId);
    }

    /**
     * Lowers what each sale line and each of its sources delivered, and the quantity of each source
     * by `source_quantity`; a source left with nothing goes.
     *
     * @param  list<array{sale_line_id: string, stock_location_id: string|null, delivered: int, source_quantity: int}>  $rows
     */
    public function uncount(Sale $sale, array $rows, string $organizationId): void
    {
        $rows = collect($rows);
        $this->addToLines($sale, $rows->groupBy('sale_line_id')->map(fn (Collection $rows): int => -(int) $rows->sum('delivered')), $organizationId);
        $this->lowerSources($rows->whereNotNull('stock_location_id'), $organizationId);
        $this->refreshFullyDelivered($sale, $organizationId);
    }

    /** @param Collection<string, int> $quantities keyed by sale line id, negative to lower */
    private function addToLines(Sale $sale, Collection $quantities, string $organizationId): void
    {
        if ($quantities->isEmpty()) {
            return;
        }

        $values = $quantities->map(fn (): string => '(?::uuid, ?::bigint)')->implode(', ');
        DB::update(
            "UPDATE sale_lines SET delivered_quantity = sale_lines.delivered_quantity + delivered.quantity, updated_at = ? FROM (VALUES {$values}) AS delivered(id, quantity) WHERE sale_lines.organization_id = ? AND sale_lines.sale_id = ? AND sale_lines.id = delivered.id",
            [now(), ...$quantities->flatMap(fn (int $quantity, string $id): array => [$id, $quantity])->values()->all(), $organizationId, $sale->id],
        );
    }

    /** @param Collection<int, array{sale_line_id: string, stock_location_id: string, quantity: int}> $rows */
    private function raiseSources(Collection $rows, bool $raisesQuantity, string $organizationId): void
    {
        if ($rows->isEmpty()) {
            return;
        }

        $now = now();
        $bySource = $rows
            ->groupBy(fn (array $row): string => "{$row['sale_line_id']}:{$row['stock_location_id']}")
            ->map(fn (Collection $rows): array => [...$rows->first(), 'quantity' => (int) $rows->sum('quantity')]);
        $values = $bySource->map(fn (): string => '(?::uuid, ?::uuid, ?::uuid, ?::uuid, ?::bigint, ?::bigint, ?::timestamp, ?::timestamp)')->implode(', ');
        $bindings = $bySource->flatMap(fn (array $source): array => [
            (string) Str::uuid7(), $organizationId, $source['sale_line_id'], $source['stock_location_id'], $source['quantity'], $source['quantity'], $now, $now,
        ])->values()->all();

        DB::insert(
            "INSERT INTO sale_line_sources (id, organization_id, sale_line_id, stock_location_id, quantity, delivered_quantity, created_at, updated_at) VALUES {$values}
            ON CONFLICT (organization_id, sale_line_id, stock_location_id) DO UPDATE SET
                delivered_quantity = sale_line_sources.delivered_quantity + EXCLUDED.delivered_quantity,
                quantity = sale_line_sources.quantity + CASE WHEN CAST(? AS boolean) THEN EXCLUDED.quantity ELSE 0 END,
                updated_at = EXCLUDED.updated_at",
            [...$bindings, $raisesQuantity],
        );
    }

    /** @param Collection<int, array{sale_line_id: string, stock_location_id: string, delivered: int, source_quantity: int}> $rows */
    private function lowerSources(Collection $rows, string $organizationId): void
    {
        if ($rows->isEmpty()) {
            return;
        }

        $bySource = $rows
            ->groupBy(fn (array $row): string => "{$row['sale_line_id']}:{$row['stock_location_id']}")
            ->map(fn (Collection $rows): array => [
                $rows->first()['sale_line_id'],
                $rows->first()['stock_location_id'],
                (int) $rows->sum('delivered'),
                (int) $rows->sum('source_quantity'),
            ]);
        $values = $bySource->map(fn (): string => '(?::uuid, ?::uuid, ?::bigint, ?::bigint)')->implode(', ');
        $bindings = $bySource->flatten()->all();

        DB::delete(
            "DELETE FROM sale_line_sources USING (VALUES {$values}) AS lowered(sale_line_id, stock_location_id, delivered, quantity) WHERE sale_line_sources.organization_id = ? AND sale_line_sources.sale_line_id = lowered.sale_line_id AND sale_line_sources.stock_location_id = lowered.stock_location_id AND sale_line_sources.quantity = lowered.quantity",
            [...$bindings, $organizationId],
        );
        DB::update(
            "UPDATE sale_line_sources SET delivered_quantity = sale_line_sources.delivered_quantity - lowered.delivered, quantity = sale_line_sources.quantity - lowered.quantity, updated_at = ? FROM (VALUES {$values}) AS lowered(sale_line_id, stock_location_id, delivered, quantity) WHERE sale_line_sources.organization_id = ? AND sale_line_sources.sale_line_id = lowered.sale_line_id AND sale_line_sources.stock_location_id = lowered.stock_location_id",
            [now(), ...$bindings, $organizationId],
        );
    }

    private function refreshFullyDelivered(Sale $sale, string $organizationId): void
    {
        $sale->is_fully_delivered = !SaleLine::query()
            ->where('organization_id', $organizationId)
            ->where('sale_id', $sale->id)
            ->whereColumn('delivered_quantity', '<', 'quantity')
            ->exists();
        $sale->save();
    }
}
