<?php

namespace Ronu\RestGenericClass\Core\Services\Support;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use WeakMap;

/**
 * Records of a table whose primary key has several columns. Eloquent knows one key column, so the value of
 * the first one stood for every row that shares it: `show` answered any of them, and `update` and `delete`
 * wrote all of them.
 *
 * A record is addressed by its whole key: `value1,value2` in key order, or an object with every key column
 * (also as JSON text, for values that contain commas). Part of a key is a 400.
 */
final class CompositeKey
{
    /** @var WeakMap<object, array<string, list<string>>>|null */
    private static ?WeakMap $keys = null;

    /** @return list<string> the key columns; empty when the key is a single column */
    public static function columns(Model $model): array
    {
        if (!self::enabled()) {
            return [];
        }

        $declared = defined($model::class . '::COMPOSITE_KEY') ? $model::COMPOSITE_KEY : null;
        if (is_array($declared)) {
            return count($declared) > 1 ? array_values($declared) : [];
        }

        // An auto-increment key is a single column: no need to ask the database.
        if ($model->getIncrementing() || !is_string($model->getKeyName())) {
            return [];
        }

        $connection = $model->getConnection();
        self::$keys ??= new WeakMap();
        $known = self::$keys[$connection] ?? [];
        $table = $model->getTable();

        if (!array_key_exists($table, $known)) {
            $known[$table] = self::fromSchema($connection, $table);
            self::$keys[$connection] = $known;
        }

        return in_array($model->getKeyName(), $known[$table], true) ? $known[$table] : [];
    }

    /**
     * The record with this key, or null.
     *
     * @param mixed $query an Eloquent builder or relation of the model
     */
    public static function find(mixed $query, mixed $id, array $select = ['*']): ?Model
    {
        $model = $query->getModel();
        $columns = self::columns($model);

        if ($columns === []) {
            return $query->find($id, $select);
        }

        foreach (self::parse($model, $columns, $id) as $column => $value) {
            $query->where($model->qualifyColumn($column), '=', $value);
        }

        return $query->first($select);
    }

    public static function findOrFail(mixed $query, mixed $id): Model
    {
        if (self::columns($query->getModel()) === []) {
            return $query->findOrFail($id);
        }

        return self::find($query, $id)
            ?? throw (new ModelNotFoundException())->setModel($query->getModel()::class, is_scalar($id) ? $id : json_encode($id));
    }

    /** For the operations that take a list of single values: they would reach every row that shares one. */
    public static function assertSingle(Model $model, string $operation): void
    {
        $columns = self::columns($model);
        if ($columns !== []) {
            throw new HttpException(400, "{$operation}: " . self::message($model, $columns));
        }
    }

    /**
     * @param list<string> $columns
     * @return array<string, mixed>
     */
    private static function parse(Model $model, array $columns, mixed $id): array
    {
        if (is_string($id) && str_starts_with($id, '{')) {
            $decoded = json_decode($id, true);
            $id = is_array($decoded) ? $decoded : $id;
        }
        if (is_scalar($id)) {
            $values = explode(',', (string) $id);
            $id = count($values) === count($columns) ? array_combine($columns, $values) : [];
        }

        $key = [];
        foreach ($columns as $column) {
            $value = is_array($id) ? ($id[$column] ?? null) : null;
            if (!is_scalar($value) || $value === '') {
                throw new HttpException(400, self::message($model, $columns));
            }
            $key[$column] = $value;
        }

        return $key;
    }

    /** @param list<string> $columns */
    private static function message(Model $model, array $columns): string
    {
        return class_basename($model) . ' has a composite key: address a record by all of its columns (' . implode(',', $columns) . ').';
    }

    /** @return list<string> */
    private static function fromSchema(mixed $connection, string $table): array
    {
        try {
            foreach ($connection->getSchemaBuilder()->getIndexes($table) as $index) {
                if ($index['primary'] ?? false) {
                    return count($index['columns']) > 1 ? array_values($index['columns']) : [];
                }
            }
        } catch (\Throwable) {
            // Not a relational connection, or a view.
        }

        return [];
    }

    private static function enabled(): bool
    {
        try {
            return (bool) config('rest-generic-class.strict_composite_keys', true);
        } catch (\Throwable) {
            return true; // outside an application
        }
    }
}
