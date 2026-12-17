<?php

declare(strict_types=1);

namespace Lahatre\Sentinel;

use Carbon\CarbonInterface;
use Closure;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Date;
use Lahatre\Sentinel\Exceptions\SentinelException;

/**
 * Applies a give, remove or sync to the rows of one owner, in a number of queries that does not grow
 * with the number of values: one read, then at most one insert, one delete and one update per distinct
 * end date.
 */
final class AssignmentWriter
{
    public const string GIVE = 'give';

    public const string REMOVE = 'remove';

    /** Kept rows keep their end date; new rows are permanent. */
    public const string SYNC = 'sync';

    /** Every listed row gets exactly its given end date. */
    public const string SYNC_DATES = 'sync-dates';

    /**
     * @param  Closure(): Builder  $rows  the owner's rows, fresh on each call
     * @param  array<int|string, ?CarbonInterface>  $targets  key => end date
     * @param  self::GIVE|self::REMOVE|self::SYNC|self::SYNC_DATES  $mode
     * @param  array<string, mixed>  $rowBase  columns every inserted row carries
     */
    public static function write(Closure $rows, string $foreignKey, array $targets, string $mode, array $rowBase, bool $withExpiry): void
    {
        if ($mode === self::REMOVE) {
            if ($targets !== []) {
                $rows()->whereIn($foreignKey, array_keys($targets))->delete();
            }

            return;
        }

        $current = [];

        foreach ($rows()->get($withExpiry ? [$foreignKey, 'expires_at'] : [$foreignKey]) as $row) {
            $current[(string) $row->{$foreignKey}] = $withExpiry ? PermissionQuery::date($row->expires_at) : null;
        }

        $inserts = [];
        $updates = [];

        foreach ($targets as $key => $expiresAt) {
            if (!array_key_exists((string) $key, $current)) {
                $inserts[] = $rowBase + [$foreignKey => $key] + ($withExpiry ? ['expires_at' => $expiresAt] : []);

                continue;
            }

            if ($withExpiry && $mode !== self::SYNC && !self::sameDate($current[(string) $key], $expiresAt)) {
                $updates[$expiresAt === null ? '' : (string) $expiresAt->getTimestamp()][] = $key;
            }
        }

        $targetKeys = array_map(strval(...), array_keys($targets));
        $deletes = $mode === self::GIVE ? [] : array_values(array_diff(array_keys($current), $targetKeys));

        if ($deletes !== []) {
            $rows()->whereIn($foreignKey, $deletes)->delete();
        }

        if ($inserts !== []) {
            $rows()->insert($inserts);
        }

        foreach ($updates as $keys) {
            $rows()->whereIn($foreignKey, $keys)->update(['expires_at' => $targets[$keys[0]]]);
        }
    }

    /** An end date stored in the application timezone, refused when it is not in the future. */
    public static function expiry(?\DateTimeInterface $expiresAt): ?CarbonInterface
    {
        if ($expiresAt === null) {
            return null;
        }

        $date = Date::instance($expiresAt)->setTimezone(config('app.timezone'));

        if (!$date->greaterThan(Date::now())) {
            throw SentinelException::expiryNotInFuture($expiresAt);
        }

        return $date;
    }

    private static function sameDate(?CarbonInterface $first, ?CarbonInterface $second): bool
    {
        if ($first === null || $second === null) {
            return $first === $second;
        }

        return $first->getTimestamp() === $second->getTimestamp();
    }
}
