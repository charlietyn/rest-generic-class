<?php

namespace Ronu\RestGenericClass\Core\Services\Support;

use Closure;
use Illuminate\Database\Eloquent\Builder;
use Symfony\Component\HttpKernel\Exception\HttpException;

class OperFilterPipeline
{
    private Closure $applyFilters;
    private Closure $getDepth;
    private Closure $setDepth;
    private Closure $addConditionCount;
    private Closure $getConditionCount;

    public function __construct(
        private RelationResolver $relationResolver,
        callable $applyFilters,
        callable $getDepth,
        callable $setDepth,
        callable $addConditionCount,
        callable $getConditionCount
    ) {
        $this->applyFilters = Closure::fromCallable($applyFilters);
        $this->getDepth = Closure::fromCallable($getDepth);
        $this->setDepth = Closure::fromCallable($setDepth);
        $this->addConditionCount = Closure::fromCallable($addConditionCount);
        $this->getConditionCount = Closure::fromCallable($getConditionCount);
    }

    public function normalize(mixed $oper): array
    {
        if (empty($oper)) {
            return [];
        }

        $oper = JsonParameter::decode($oper, 'oper');

        if (!is_array($oper)) {
            return [];
        }

        if (array_is_list($oper)) {
            return ['and' => $oper];
        }

        $normalized = [];
        foreach ($oper as $key => $value) {
            if (in_array($key, ['and', 'or'], true) && !is_array($value)) {
                throw new HttpException(400, "Logical operator '{$key}' must have array value.");
            }

            $normalized[$key] = $value;
        }

        return $normalized;
    }

    public function apply(
        Builder $query,
        mixed $oper,
        string $boolean = 'and',
        object|string|null $modelClass = null,
        object|string|null $defaultModel = null
    ): Builder {
        ($this->setDepth)(($this->getDepth)() + 1);
        $maxDepth = config('rest-generic-class.filtering.max_depth', 5);

        if (($this->getDepth)() > $maxDepth) {
            throw new HttpException(400, "Maximum nesting depth ({$maxDepth}) exceeded.");
        }

        try {
            $normalized = $this->normalize($oper);

            if (empty($normalized)) {
                return $query;
            }

            $modelClass = $modelClass ?? $defaultModel;
            $baseOper = $this->relationResolver->stripFilters($normalized);
            $relationFilters = $this->relationResolver->extractFilters($normalized, $modelClass);

            if (!empty($baseOper)) {
                ($this->addConditionCount)($this->countConditions($baseOper, $modelClass));

                $maxConditions = config('rest-generic-class.filtering.max_conditions', 100);
                if (($this->getConditionCount)() > $maxConditions) {
                    throw new HttpException(400, "Maximum conditions ({$maxConditions}) exceeded.");
                }

                $query = ($this->applyFilters)($query, $baseOper, $boolean, $modelClass, ($this->getDepth)(), $this);
            }

            foreach ($relationFilters as $relationPath => $subOper) {
                $query = $this->applyNestedWhereHas($query, $relationPath, $subOper, $boolean, $modelClass);
            }

            return $query;
        } finally {
            ($this->setDepth)(($this->getDepth)() - 1);
        }
    }

    /**
     * `$boolean` joins the whereHas to `$query`; `$innerBoolean` (default: `$boolean`, as before 3.2)
     * is what the relation's own sub-oper and further hops of `a.b` use. A relation node inside an
     * `or` list passes `'or'` / `'and'`: the node is OR-ed with its siblings, while its own keys keep
     * the top-level AND meaning.
     */
    public function applyNestedWhereHas(
        Builder $query,
        string $relationPath,
        mixed $subOper,
        string $boolean,
        object|string $currentModel,
        ?string $innerBoolean = null
    ): Builder {
        $method = $boolean === 'or' ? 'orWhereHas' : 'whereHas';
        $inner = $innerBoolean ?? $boolean;

        if (str_contains($relationPath, '.')) {
            $segments = explode('.', $relationPath);
            $firstRelation = array_shift($segments);
            $remainingPath = implode('.', $segments);
            $relatedModel = $this->relationResolver->relatedModel($currentModel, $firstRelation);

            return $query->{$method}($firstRelation, function ($relationQuery) use ($remainingPath, $subOper, $inner, $relatedModel) {
                if ($remainingPath) {
                    $this->applyNestedWhereHas($relationQuery, $remainingPath, $subOper, $inner, $relatedModel, $inner);
                } else {
                    $this->apply($relationQuery, $subOper, $inner, $relatedModel, $relatedModel);
                }
            });
        }

        $relatedModel = $this->relationResolver->relatedModel($currentModel, $relationPath);

        return $query->{$method}($relationPath, function ($relationQuery) use ($subOper, $inner, $relatedModel) {
            $this->apply($relationQuery, $subOper, $inner, $relatedModel, $relatedModel);
        });
    }

    /**
     * A relation node found inside an `and` / `or` list (3.2): `{"user": {...}}` or the dot form
     * `user.email|ilike|%x%`. `$boolean` is the list's: whereHas in an `and` list, orWhereHas in an
     * `or` list. `$depth` is the nesting level of the list; each relation hop adds one (`user.role`
     * two), as the nested form `{"user": {"role": …}}` does. The relation must be one the model allows.
     */
    public function applyListRelation(
        Builder $query,
        string $relationPath,
        mixed $subOper,
        string $boolean,
        object|string $model,
        int $depth
    ): Builder {
        // Same whitelist and the same 400 as a top-level relation key, for every hop of `a.b`.
        $hopModel = $model;
        foreach (explode('.', $relationPath) as $hop) {
            $this->relationResolver->extractFilters([$hop => $subOper], $hopModel);
            $hopModel = $this->relationResolver->relatedModel($hopModel, $hop);
        }

        $previous = ($this->getDepth)();
        // apply() adds the last hop; the hops before it of a path `a.b` count here.
        ($this->setDepth)($depth + substr_count($relationPath, '.'));

        try {
            return $this->applyNestedWhereHas($query, $relationPath, $subOper, $boolean, $model, 'and');
        } finally {
            ($this->setDepth)($previous);
        }
    }

    /**
     * `user.email` → `['user', 'email']`, `user.role.name` → `['user.role', 'name']` when the first
     * segment is a relation `$model` allows for filtering; `null` otherwise (an own-table qualifier
     * such as `users.name`, a misspelt column…), which keeps the column 400 of ColumnGuard.
     *
     * @return array{0: string, 1: string}|null
     */
    public function relationField(string $field, object|string|null $model): ?array
    {
        $field = trim($field);
        // An expression or a JSON path (`meta->a.b`) is never a relation field.
        if ($model === null || !str_contains($field, '.') || str_contains($field, '(') || str_contains($field, '->')) {
            return null;
        }

        $dot = strrpos($field, '.');
        $path = substr($field, 0, $dot);
        $column = substr($field, $dot + 1);
        $first = explode('.', $path)[0];

        if ($path === '' || $column === '') {
            return null;
        }

        $instance = is_string($model) ? new $model : $model;
        if (method_exists($instance, 'getTable')) {
            $table = $instance->getTable();
            $own = [$table, str_contains($table, '.') ? substr($table, strrpos($table, '.') + 1) : $table];
            // `users.name` / `audit.system_logs.action`: the model's own column, as before 3.2.
            if (in_array($path, $own, true)) {
                return null;
            }
        }

        try {
            $allowed = $this->relationResolver->allowedFor($instance);
        } catch (HttpException) {
            // Strict mode without RELATIONS: no relation is filterable, the column 400 stands.
            return null;
        }

        return in_array($first, $allowed, true) ? [$path, $column] : null;
    }

    /**
     * Every condition string counts once, at any depth of and/or groups (3.2: nested groups used to
     * count as one). Relation nodes and dot-form relation strings are counted by the apply() of the
     * relation they open.
     */
    private function countConditions(mixed $conditions, object|string|null $model): int
    {
        if (is_string($conditions)) {
            $field = explode('|', $conditions, 2)[0];

            return str_contains($conditions, '|') && $this->relationField($field, $model) !== null ? 0 : 1;
        }

        if (!is_array($conditions)) {
            return 1;
        }

        $count = 0;
        foreach ($conditions as $key => $value) {
            if (is_string($key) && !in_array($key, ['and', 'or'], true)) {
                continue;
            }
            $count += $this->countConditions($value, $model);
        }

        return $count;
    }
}
