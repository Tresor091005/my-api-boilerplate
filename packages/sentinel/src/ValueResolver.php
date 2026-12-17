<?php

declare(strict_types=1);

namespace Lahatre\Sentinel;

use BackedEnum;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Lahatre\Sentinel\Exceptions\SentinelException;
use Lahatre\Sentinel\Exceptions\UnknownPermission;
use Lahatre\Sentinel\Models\Permission;
use Lahatre\Sentinel\Models\Role;

/**
 * Turns the values a write or a query scope accepts (name, id, backed enum, model, arrays and collections
 * of them) into keys, in at most one query. An int, or with uuid or ulid keys a string shaped like a key,
 * is a key; any other string or an enum is a name.
 */
final class ValueResolver
{
    /**
     * @param  array<mixed>  $values
     * @return list<int|string|BackedEnum|Role|Permission>
     */
    public static function flatten(array $values): array
    {
        $flat = [];

        foreach ($values as $value) {
            if ($value instanceof Collection) {
                $value = $value->all();
            }

            if (is_array($value)) {
                array_push($flat, ...self::flatten($value));

                continue;
            }

            $flat[] = $value;
        }

        return $flat;
    }

    /**
     * Keys of the roles a subject may be given in this scope and team. Strict: anything unusable throws;
     * otherwise it is left out.
     *
     * @param  list<mixed>  $values
     * @param  array<string, int|string>  $byValue  filled with each name or id given => its key
     * @return list<int|string>
     */
    public static function roles(array $values, string $scope, int|string|null $team, bool $strict = true, array &$byValue = []): array
    {
        $teamKey = Settings::teamKey();
        $teams = Settings::teamsEnabled();
        [$names, $ids, $keys] = self::split($values, Settings::roleModel(), 'role');

        $rows = self::lookup('roles', $names, $ids, $scope, function (Builder $query) use ($teams, $teamKey, $team): void {
            if ($teams) {
                $query->where(fn (Builder $query): Builder => $query->where($teamKey, $team)->orWhereNull($teamKey));
            }
        });

        $accept = function (int|string $key, string $name, string $rowScope, mixed $rowTeam) use ($scope, $team, $teams, $strict, &$keys): bool {
            if ($rowScope !== $scope) {
                self::fail($strict, SentinelException::wrongScope('Role', $name, $rowScope, $scope));

                return false;
            }

            if ($teams && $rowTeam !== null && (string) $rowTeam !== (string) $team) {
                self::fail($strict, SentinelException::roleOfAnotherTeam($name));

                return false;
            }

            $keys[] = $key;

            return true;
        };

        foreach ($values as $value) {
            if ($value instanceof Role && self::trashed($value)) {
                self::fail($strict, SentinelException::unknownRole((string) $value->name, $scope));
            } elseif ($value instanceof Role) {
                $accept($value->getKey(), (string) $value->name, (string) $value->scope, $teams ? $value->getAttribute($teamKey) : null);
            }
        }

        self::collect($rows, $names, $ids, $scope, $strict, 'role', $byValue, fn (object $row): bool => $accept(
            $row->id,
            (string) $row->name,
            (string) $row->scope,
            $teams ? $row->{$teamKey} : null,
        ));

        return array_values(array_unique($keys, SORT_REGULAR));
    }

    /**
     * Keys of the permissions of a scope.
     *
     * @param  list<mixed>  $values
     * @param  array<string, int|string>  $byValue  filled with each name or id given => its key
     * @return list<int|string>
     */
    public static function permissions(array $values, string $scope, bool $strict = true, array &$byValue = []): array
    {
        [$names, $ids, $keys] = self::split($values, Settings::permissionModel(), 'permission');
        $rows = self::lookup('permissions', $names, $ids, $scope);

        $accept = function (int|string $key, string $name, string $rowScope) use ($scope, $strict, &$keys): bool {
            if ($rowScope !== $scope) {
                self::fail($strict, SentinelException::wrongScope('Permission', $name, $rowScope, $scope));

                return false;
            }

            $keys[] = $key;

            return true;
        };

        foreach ($values as $value) {
            if ($value instanceof Permission && self::trashed($value)) {
                self::fail($strict, new UnknownPermission((string) $value->name, $scope));
            } elseif ($value instanceof Permission) {
                $accept($value->getKey(), (string) $value->name, (string) $value->scope);
            }
        }

        self::collect($rows, $names, $ids, $scope, $strict, 'permission', $byValue, fn (object $row): bool => $accept(
            $row->id,
            (string) $row->name,
            (string) $row->scope,
        ));

        return array_values(array_unique($keys, SORT_REGULAR));
    }

    public static function name(string|BackedEnum $value): string
    {
        return $value instanceof BackedEnum ? (string) $value->value : $value;
    }

    /**
     * @param  list<mixed>  $values
     * @param  class-string  $modelClass
     * @return array{0: list<string>, 1: list<int|string>, 2: list<int|string>}
     */
    private static function split(array $values, string $modelClass, string $kind): array
    {
        $names = [];
        $ids = [];

        foreach ($values as $value) {
            match (true) {
                is_int($value), is_string($value) && self::isStringKey($value) => $ids[] = $value,
                is_string($value), $value instanceof BackedEnum                => $names[] = self::name($value),
                $value instanceof $modelClass                                  => null,
                default                                                        => throw SentinelException::invalidValue($kind, get_debug_type($value)),
            };
        }

        return [array_values(array_unique($names)), array_values(array_unique($ids)), []];
    }

    /**
     * @param  'roles'|'permissions'  $table
     * @param  list<string>  $names
     * @param  list<int|string>  $ids
     * @return Collection<int, \stdClass>
     */
    private static function lookup(string $table, array $names, array $ids, string $scope, ?\Closure $nameConstraint = null): Collection
    {
        if ($names === [] && $ids === []) {
            return new Collection;
        }

        return PermissionQuery::notDeleted(PermissionQuery::table($table), $table)
            ->where(function (Builder $query) use ($names, $ids, $scope, $nameConstraint): void {
                if ($names !== []) {
                    $query->where(function (Builder $query) use ($names, $scope, $nameConstraint): void {
                        $query->where('scope', $scope)->whereIn('name', $names);

                        if ($nameConstraint !== null) {
                            $nameConstraint($query);
                        }
                    });
                }

                if ($ids !== []) {
                    $query->orWhereIn('id', $ids);
                }
            })
            ->get();
    }

    /**
     * @param  Collection<int, \stdClass>  $rows
     * @param  list<string>  $names
     * @param  list<int|string>  $ids
     * @param  array<string, int|string>  $byValue
     * @param  \Closure(object): bool  $accept
     */
    private static function collect(Collection $rows, array $names, array $ids, string $scope, bool $strict, string $kind, array &$byValue, \Closure $accept): void
    {
        $foundNames = [];
        $foundIds = [];

        foreach ($rows as $row) {
            $isNamed = in_array((string) $row->name, $names, true) && (string) $row->scope === $scope;
            $isId = in_array((string) $row->id, array_map(strval(...), $ids), true);

            if ($isNamed) {
                $foundNames[(string) $row->name] = true;
            }

            if ($isId) {
                $foundIds[(string) $row->id] = true;
            }

            if ($accept($row)) {
                $key = is_int($row->id) ? $row->id : (string) $row->id;

                if ($isNamed) {
                    $byValue[(string) $row->name] = $key;
                }

                if ($isId) {
                    $byValue[(string) $row->id] = $key;
                }
            }
        }

        foreach ($names as $name) {
            if (!isset($foundNames[$name])) {
                self::fail($strict, $kind === 'role' ? SentinelException::unknownRole($name, $scope) : new UnknownPermission($name, $scope));
            }
        }

        foreach ($ids as $id) {
            if (!isset($foundIds[(string) $id])) {
                self::fail($strict, $kind === 'role' ? SentinelException::unknownRole((string) $id, $scope) : new UnknownPermission((string) $id, $scope));
            }
        }
    }

    private static function trashed(Role|Permission $model): bool
    {
        return method_exists($model, 'trashed') && $model->trashed();
    }

    /** With uuid or ulid keys, a string shaped like a key is a key, not a name. */
    private static function isStringKey(string $value): bool
    {
        return match (Settings::keyType()) {
            'int'  => false,
            'uuid' => Str::isUuid($value),
            'ulid' => Str::isUlid($value),
        };
    }

    private static function fail(bool $strict, \Throwable $exception): void
    {
        if ($strict) {
            throw $exception;
        }
    }
}
