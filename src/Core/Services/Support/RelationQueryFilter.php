<?php

namespace Ronu\RestGenericClass\Core\Services\Support;

use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Eloquent\Builder;
use Ronu\RestGenericClass\Core\Traits\HasDynamicOrderBy;
use Symfony\Component\HttpKernel\Exception\HttpException;

class RelationQueryFilter
{
    use HasDynamicOrderBy;

    /**
     * Apply equality filters: { "field": "value" } or { "field": [1,2,3] }.
     */
    public function applyEq(Relation $query, array $eq): void
    {
        $this->applyEquality($query, $eq);
    }

    private function applyEquality(Relation|Builder $query, array $eq): void
    {
        foreach ($eq as $field => $value) {
            if ($field === '_relation' || $field === '_scenario') {
                continue;
            }
            $this->guard($query, (string) $field);

            if (is_array($value)) {
                $query->whereIn($field, $value);
            } elseif ($value === null) {
                $query->whereNull($field);
            } else {
                $query->where($field, '=', $value);
            }
        }
    }

    /**
     * Apply complex oper filters.
     *
     * Supports format:
     *   { "and": ["field operator value", ...], "or": ["field operator value", ...] }
     */
    public function applyOper(Relation $query, array $oper): void
    {
        $this->applyOperations($query, $oper);
    }

    private function applyOperations(Relation|Builder $query, array $oper): void
    {
        if (empty($oper)) {
            return;
        }

        if (array_is_list($oper)) {
            $oper = ['and' => $oper];
        }
        foreach ($oper as $logic => $conditions) {
            if (!in_array($logic, ['and', 'or'], true)) {
                $this->reject("Unsupported logical key '{$logic}'. Only 'and' and 'or' are allowed.");
            } elseif (!is_array($conditions)) {
                throw new HttpException(400, "Logical operator '{$logic}' must have array value.");
            }
        }

        if (isset($oper['and'])) {
            $query->where(function ($q) use ($oper) {
                foreach ($oper['and'] as $condition) {
                    $this->assertText($condition);
                    $this->applySingleCondition($q, $condition, 'and');
                }
            });
        }

        if (isset($oper['or'])) {
            $query->where(function ($q) use ($oper) {
                foreach ($oper['or'] as $condition) {
                    $this->assertText($condition);
                    $this->applySingleCondition($q, $condition, 'or');
                }
            });
        }
    }

    /**
     * Parse a single condition string: "field operator value", or "field|operator|value" as in the main list.
     *
     * Supported operators: =, !=, <, >, <=, >=, like, not like, ilike, not ilike,
     * in, not in, between, not between, null, not null.
     */
    public function applySingleCondition($query, string $condition, string $boolean): void
    {
        $condition = $this->fromPipes(trim($condition));

        if (preg_match('/^(.+?)\s+(not\s+null|null)$/i', $condition, $m)) {
            $field = trim($m[1]);
            $this->guard($query, $field);
            $op = strtolower(trim($m[2]));

            if ($op === 'null') {
                $query->whereNull($field, $boolean);
            } else {
                $query->whereNotNull($field, $boolean);
            }

            return;
        }

        if (preg_match('/^(.+?)\s+(not\s+between|between)\s+(.+)$/i', $condition, $m)) {
            $field = trim($m[1]);
            $this->guard($query, $field);
            $op = strtolower(trim($m[2]));
            $values = array_map('trim', explode(',', $m[3]));

            if (count($values) === 2) {
                if ($op === 'between') {
                    $query->whereBetween($field, $values, $boolean);
                } else {
                    $query->whereNotBetween($field, $values, $boolean);
                }
            } else {
                $this->reject("The '{$op}' operator requires exactly two values.");
            }

            return;
        }

        if (preg_match('/^(.+?)\s+(not\s+in|in)\s+(.+)$/i', $condition, $m)) {
            $field = trim($m[1]);
            $this->guard($query, $field);
            $op = strtolower(trim($m[2]));
            $rawValues = trim($m[3], '[] ');
            $values = array_map('trim', explode(',', $rawValues));

            if ($op === 'in') {
                $query->whereIn($field, $values, $boolean);
            } else {
                $query->whereNotIn($field, $values, $boolean);
            }

            return;
        }

        $operators = ['not ilike', 'not like', 'ilike', 'like', '!=', '>=', '<=', '>', '<', '='];

        foreach ($operators as $op) {
            $pos = stripos($condition, " {$op} ");
            if ($pos === false) {
                continue;
            }

            $field = trim(substr($condition, 0, $pos));
            $this->guard($query, $field);
            $value = trim(substr($condition, $pos + strlen($op) + 2));
            $normalizedOp = strtolower($op);

            if (in_array($normalizedOp, ['like', 'not like'], true)) {
                $value = str_contains($value, '%') ? $value : "%{$value}%";
                $method = $boolean === 'or' ? 'orWhere' : 'where';
                $query->{$method}($field, $op, $value);
            } elseif (in_array($normalizedOp, ['ilike', 'not ilike'], true)) {
                $value = str_contains($value, '%') ? $value : "%{$value}%";
                $method = $boolean === 'or' ? 'orWhereRaw' : 'whereRaw';
                $negation = str_starts_with($normalizedOp, 'not') ? 'NOT ' : '';
                $wrapped = $query->getConnection()->getQueryGrammar()->wrap($field);
                $query->{$method}("{$wrapped} {$negation}ILIKE ?", [$value]);
            } elseif ($boolean === 'or') {
                $query->orWhere($field, $op, $value);
            } else {
                $query->where($field, $op, $value);
            }

            return;
        }

        $this->reject("Invalid condition: '{$condition}'. Expected 'field operator value' or 'field|operator|value'.");
    }

    /** `price|>=|10` is `price >= 10`; anything else is left as it came. */
    private function fromPipes(string $condition): string
    {
        if (!preg_match('/^([\w.]+)\|([^|]+)(?:\|(.*))?$/s', $condition, $part)) {
            return $condition;
        }

        $operator = strtolower(trim($part[2]));
        $operator = preg_replace('/^not[ _]?(?=(?:null|between|in|like|ilike)$)/', 'not ', $operator);
        $known = ['=', '!=', '<', '>', '<=', '>=', 'like', 'not like', 'ilike', 'not ilike', 'in', 'not in', 'between', 'not between', 'null', 'not null'];
        if (!in_array($operator, $known, true)) {
            return $condition;
        }

        return rtrim("{$part[1]} {$operator} " . (str_ends_with($operator, 'null') ? '' : ($part[3] ?? '')));
    }

    private function assertText(mixed $condition): void
    {
        if (!is_string($condition)) {
            throw new HttpException(400, 'oper: every condition of a relation endpoint is a text.');
        }
    }

    /** A condition that is not understood used to be left out, and the list came back without the filter. */
    private function reject(string $message): void
    {
        try {
            $strict = (bool) config('rest-generic-class.filtering.reject_invalid_relation_filters', true);
        } catch (\Throwable) {
            $strict = true; // outside an application
        }
        if ($strict) {
            throw new HttpException(400, $message);
        }
    }

    /** The related model's hidden columns are not filterable here either (ColumnGuard). */
    private function guard($query, string $field): void
    {
        $model = $query instanceof Relation ? $query->getRelated() : ($query instanceof Builder ? $query->getModel() : null);
        if ($model) {
            ColumnGuard::assertQueryable($model, $field, 'filter');
        }
    }

    /**
     * Apply ordering: [{"field":"asc"}, {"field2":"desc"}].
     */
    public function applyOrdering(Relation $query, array $orderby): void
    {
        $this->applyDynamicOrderBy($query, $orderby, $query->getRelated());
    }

    public function applyAggregateOrdering(Relation $query, array $orderby, array $aliases): void
    {
        $this->applyDynamicAggregateOrderBy($query, $orderby, $query->getRelated(), $aliases);
    }

    /** Reuse the endpoint's space-separated filter syntax, qualifying joined columns. */
    public function applyAggregateFilters(Builder $query, array $eq, array $oper): void
    {
        $qualified = [];
        foreach ($eq as $field => $value) {
            $qualified[$query->getModel()->qualifyColumn($field)] = $value;
        }
        $this->applyEquality($query, $qualified);
        foreach ($oper as $logic => &$conditions) {
            if (!in_array($logic, ['and', 'or'], true) || !is_array($conditions)) {
                throw new \Symfony\Component\HttpKernel\Exception\HttpException(400, 'oper: relation endpoints require and/or condition lists.');
            }
            foreach ($conditions as &$condition) {
                if (!is_string($condition) || !preg_match('/^([a-zA-Z_][a-zA-Z0-9_.]*)\s+(.+)$/D', trim($condition), $match)) {
                    throw new \Symfony\Component\HttpKernel\Exception\HttpException(400, 'oper: expected a space-separated condition.');
                }
                if (!preg_match('/^(?:not\s+null|null)$/iD', $match[2])
                    && !preg_match('/^(?:not\s+between|not\s+in|not\s+ilike|not\s+like|between|in|ilike|like|!=|>=|<=|>|<|=)\s+.+$/iD', $match[2])) {
                    throw new \Symfony\Component\HttpKernel\Exception\HttpException(400, 'oper: unsupported operator or missing value.');
                }
                if (preg_match('/^(?:not\s+between|between)\s+(.+)$/iD', $match[2], $range) && count(explode(',', $range[1])) !== 2) {
                    throw new \Symfony\Component\HttpKernel\Exception\HttpException(400, 'oper: between requires two values.');
                }
                $condition = $query->getModel()->qualifyColumn($match[1]).' '.$match[2];
            }
            unset($condition);
        }
        unset($conditions);
        $this->applyOperations($query, $oper);
    }
}
