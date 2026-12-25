<?php

declare(strict_types=1);

namespace Ronu\RestGenericClass\Core\Validation;

use Closure;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use WeakMap;

class DatabaseExistenceChecker
{
    /** @var WeakMap<object, array<string, string>>|null */
    private static ?WeakMap $types = null;

    public function __construct(
        private readonly string $connection = 'db',
        private readonly int $cacheTtl = 3600,
        private readonly bool $cacheEnabled = false,
        private readonly string $cacheKeyPrefix = 'validation'
    ) {
    }

    public function normalizeIds(array $ids): array
    {
        return array_values(array_unique(array_filter(
            $ids,
            static fn ($id): bool => $id !== null && $id !== ''
        )));
    }

    /** @param array|null $ids only look for these; without them it reads the whole table */
    public function getValidIdsFromTable(
        string $table,
        string $column = 'id',
        array $conditions = [],
        ?array $ids = null
    ): array {
        return $this->cached($table, $column, $conditions, $ids, function () use ($table, $column, $conditions, $ids) {
            $query = DB::connection($this->connection)->table($table);
            $this->applyConditions($query, $conditions);
            $this->onlyIds($query, $table, $column, $ids);

            return $query->pluck($column)->toArray();
        });
    }

    public function idsExistNotDeleted(
        array $ids,
        string $table,
        string $column = 'id',
        array $conditions = [],
        ?string $deletedAtColumn = 'deleted_at'
    ): bool {
        $validIds = $this->getValidIdsNotDeleted($table, $column, $conditions, $deletedAtColumn, $ids);

        return empty(array_diff($ids, $validIds));
    }

    public function idsExistWithCustomQuery(
        array $ids,
        Closure $queryCallback,
        string $column = 'id',
        array $conditions = []
    ): bool {
        $query = $queryCallback(DB::connection($this->connection)->query());

        if (!$query instanceof Builder) {
            throw new \InvalidArgumentException('Query callback must return a Query Builder instance');
        }

        $this->applyConditions($query, $conditions);

        return $query->whereIn($column, $ids)->count() === count($ids);
    }

    public function idsExistWithAnyStatus(
        array $ids,
        string $table,
        array $statuses,
        string $statusColumn = 'status',
        array $conditions = []
    ): bool {
        $scope = array_merge([$statusColumn => $statuses], $conditions);
        $validIds = $this->cached($table, 'id', $scope, $ids, function () use ($table, $statusColumn, $statuses, $conditions, $ids) {
            $query = DB::connection($this->connection)
                ->table($table)
                ->whereIn($statusColumn, $statuses);

            $this->applyConditions($query, $conditions);
            $this->onlyIds($query, $table, 'id', $ids);

            return $query->pluck('id')->toArray();
        });

        return empty(array_diff($ids, $validIds));
    }

    public function idsExistWithDateRange(
        array $ids,
        string $table,
        string $dateColumn,
        ?string $startDate = null,
        ?string $endDate = null,
        array $conditions = []
    ): bool {
        $query = DB::connection($this->connection)
            ->table($table)
            ->whereIn('id', $ids);

        if ($startDate !== null) {
            $query->where($dateColumn, '>=', $startDate);
        }

        if ($endDate !== null) {
            $query->where($dateColumn, '<=', $endDate);
        }

        $this->applyConditions($query, $conditions);

        return $query->count() === count($ids);
    }

    /** Forget what is cached for a table: its entries carry this version in the key. Works with any store. */
    public function clearValidationCache(string $table): bool
    {
        return Cache::forever($this->versionKey($table), bin2hex(random_bytes(6)));
    }

    public function clearAllValidationCache(): bool
    {
        return Cache::forever($this->versionKey('*'), bin2hex(random_bytes(6)));
    }

    /** The table without its schema: rules write `public.users` and models `users`. */
    private function versionKey(string $table): string
    {
        return "{$this->cacheKeyPrefix}:version:" . substr((string) strrchr(".{$table}", '.'), 1);
    }

    private function cached(string $table, string $column, array $conditions, ?array $ids, Closure $read): array
    {
        if (!$this->cacheEnabled) {
            return $read();
        }

        try {
            $scope = [$this->connection, Cache::get($this->versionKey('*')), Cache::get($this->versionKey($table)), $conditions];
        } catch (\Exception) {
            return $read();
        }
        if ($ids !== null) {
            $ids = array_map(strval(...), $ids);
            sort($ids);
            $scope[] = $ids;
        }

        return $this->getCachedData($this->buildCacheKey($table, $column, $scope), $read);
    }

    public function buildCacheKey(string $table, string $column, array $conditions): string
    {
        return sprintf(
            '%s:%s:%s:%s',
            $this->cacheKeyPrefix,
            $table,
            $column,
            md5(serialize($conditions))
        );
    }

    private function getValidIdsNotDeleted(
        string $table,
        string $column,
        array $conditions,
        ?string $deletedAtColumn,
        array $ids
    ): array {
        $scope = array_merge(['not_deleted' => $deletedAtColumn ?? false], $conditions);

        return $this->cached($table, $column, $scope, $ids, function () use ($table, $column, $conditions, $deletedAtColumn, $ids) {
            $query = DB::connection($this->connection)->table($table);

            if ($deletedAtColumn !== null) {
                $query->whereNull($deletedAtColumn);
            }

            $this->applyConditions($query, $conditions);
            $this->onlyIds($query, $table, $column, $ids);

            return $query->pluck($column)->toArray();
        });
    }

    private function applyConditions(Builder $query, array $conditions): void
    {
        foreach ($conditions as $column => $value) {
            if (is_array($value)) {
                $query->whereIn($column, $value);
            } else {
                $query->where($column, $value);
            }
        }
    }

    /**
     * Only the ids that the column can hold: PostgreSQL refuses the whole query for a text in an integer or uuid
     * column, and MySQL reads '5abc' as 5. The others simply do not exist.
     */
    private function onlyIds(Builder $query, string $table, string $column, ?array $ids): void
    {
        if ($ids === null) {
            return;
        }

        $type = $this->columnType($table, $column);
        if (preg_match('/^(?:(?:big|small|medium|tiny)?int(?:eger)?\d?)$/', $type)) {
            $max = match ($type) {
                'bigint', 'int8', 'integer' => PHP_INT_MAX,
                'smallint', 'int2' => 32767,
                default => 2147483647,
            };
            $ids = array_filter($ids, static fn ($id): bool => !is_bool($id)
                && ($number = filter_var($id, FILTER_VALIDATE_INT)) !== false && abs($number) <= $max);
        } elseif (in_array($type, ['uuid', 'uniqueidentifier'], true)) {
            $ids = array_filter($ids, static fn ($id): bool => is_string($id) && Str::isUuid($id));
        } else {
            $ids = array_map(static fn ($id): mixed => is_int($id) ? (string) $id : $id, $ids);
        }

        $query->whereIn($column, array_values($ids));
    }

    private function columnType(string $table, string $column): string
    {
        $key = "{$table}.{$column}";
        $connection = DB::connection($this->connection);
        self::$types ??= new WeakMap();
        $known = self::$types[$connection] ?? [];
        if (!isset($known[$key])) {
            try {
                $known[$key] = strtolower($connection->getSchemaBuilder()->getColumnType($table, $column));
            } catch (\Throwable) {
                $known[$key] = 'unknown';
            }
            self::$types[$connection] = $known;
        }

        return $known[$key];
    }

    private function getCachedData(string $cacheKey, Closure $callback): mixed
    {
        if (!$this->cacheEnabled) {
            return $callback();
        }

        try {
            return Cache::remember($cacheKey, $this->cacheTtl, $callback);
        } catch (\Exception $e) {
            Log::warning('Validation cache failed, executing query directly', [
                'cache_key' => $cacheKey,
                'error' => $e->getMessage(),
            ]);

            return $callback();
        }
    }
}
