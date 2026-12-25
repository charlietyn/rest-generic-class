<?php

namespace Ronu\RestGenericClass\Core\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOneOrMany;
use Illuminate\Foundation\Validation\ValidatesRequests;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Str;
use Ronu\RestGenericClass\Core\Authorization\Authorizers;
use Ronu\RestGenericClass\Core\Contracts\HasRestCache;
use Ronu\RestGenericClass\Core\Contracts\HasRestFieldPermissions;
use Ronu\RestGenericClass\Core\Contracts\HasRestRelations;
use Ronu\RestGenericClass\Core\Contracts\HasRestSoftDeletes;
use Ronu\RestGenericClass\Core\Extension\Eloquent\Relations\MongoBelongTo;
use Ronu\RestGenericClass\Core\Extension\Eloquent\Relations\MongoHasMany;
use Ronu\RestGenericClass\Core\Services\Support\CompositeKey;

class BaseModel extends Model implements HasRestCache, HasRestFieldPermissions, HasRestRelations, HasRestSoftDeletes
{
    use ValidatesRequests, HasFactory, Notifiable;

    /**
     * Current operation scenario (create/update).
     */
    protected string $scenario = "create";

    /**
     * The name of the model name parameters.
     */
    const MODEL = '';

    /**
     * Default columns for the model.
     */
    const columns = [];

    /**
     * Reference column for update operations.
     * When null, falls back to the model's primary key.
     */
    protected string|int|null $fieldKeyUpdate = null;

    /**
     * Soft-delete column for this model — the single source of truth.
     *
     * A model is considered soft-deletable when this resolves to a non-null
     * column name. Soft-deletable models must also `use InteractsWithSoftDelete`
     * (the canonical mechanism), which makes Laravel's native SoftDeletes
     * column-aware against this value. Models that leave this null keep the
     * historic physical-delete behaviour (full backward compatibility).
     *
     * The column is assumed to be a `timestamp NULL` (deleted_at style). A
     * boolean flag is NOT supported by this mechanism — that is a different
     * strategy and must not be wired through $softDeleteColumn.
     *
     * The generator declares this per soft-deletable model, e.g.:
     *   protected ?string $softDeleteColumn = 'deleted_at';   // or 'archived_at'
     *
     * @see \Ronu\RestGenericClass\Core\Traits\InteractsWithSoftDelete
     */
    protected ?string $softDeleteColumn = null;

    /**
     * Relations of entity.
     */
    const RELATIONS = [];

    /**
     * Parent class information for hierarchy.
     */
    const PARENT = [];

    /**
     * Field name for self-referencing hierarchy (e.g., 'parent_id', 'role_id').
     * When defined, enables hierarchical listing with the `hierarchy` parameter.
     */
    const HIERARCHY_FIELD_ID = null;

    /**
     * Models whose cache should be invalidated when this model is written.
     *
     * When a write operation (create/update/delete) succeeds on this model,
     * the cache version of every model listed here will also be bumped.
     * This solves the cross-entity staleness problem: if a User caches
     * its Role data and the Role changes, the User cache must be invalidated.
     *
     * Only needed for edge cases where the related data is included
     * without an explicit `relations` parameter (e.g., via $appends accessors).
     * For explicit eager-loaded relations, the composite version key
     * in buildCacheKey() handles invalidation automatically.
     *
     * Format: array of fully qualified model class names.
     *
     * Example:
     *   const CACHE_INVALIDATES = [\App\Models\User::class];
     *
     * @var array<int, class-string>
     */
    const CACHE_INVALIDATES = [];

    // =========================================================================
    // Role-Based Field Restriction
    // =========================================================================

    /**
     * Role-to-field restriction map.
     *
     * Declares which fields are "privileged" and which Spatie roles are allowed
     * to write them. Fields NOT listed in any role entry are considered base
     * fields and are writable by any authenticated user.
     *
     * This is the SINGLE source of truth for field-level access control.
     * Changing this array is the only action needed to update field restrictions
     * for this model.
     *
     * Format:
     *   [ 'spatie_role_name' => ['field1', 'field2', ...] ]
     *
     * Example:
     *   protected array $fieldsByRole = [
     *       'superadmin' => ['is_superuser', 'permissions'],
     *       'admin'      => ['status', 'role_id', 'is_verified'],
     *   ];
     *
     * An empty array (the default) means no field-level restrictions for
     * this model — backward compatible with all existing models.
     *
     * @var array<string, list<string>>
     */
    protected array $fieldsByRole = [];

    /**
     * Returns the list of fields the given user is NOT allowed to write,
     * derived from the $fieldsByRole map declared on this model.
     *
     * Consumed by:
     *  - FilterRequestByRole middleware  → strips denied fields from request payload
     *  - BaseRequest::mergeProhibitedRules() → adds 'prohibited' validation rules
     *
     * Decided by the bound FieldWriteAuthorizer; the default (RoleFieldWriteAuthorizer) applies:
     *  1. $fieldsByRole is empty?          → [] (no restrictions — fast path)
     *  2. $user->is_superuser === true?    → [] (unrestricted access — fast path)
     *  3. universe = unique(flatten($fieldsByRole values))
     *  4. allowed  = union of $fieldsByRole[$role] for each role the user holds
     *     (via $user->hasRole() when the user has it, e.g. Spatie's HasRoles)
     *  5. return universe − allowed
     *
     * @param  mixed $user  The currently authenticated Eloquent user model.
     * @return list<string> Field names the user cannot write.
     */
    public function getDeniedFieldsForUser(mixed $user): array
    {
        // Fast path: no restrictions declared on this model
        if (empty($this->fieldsByRole)) {
            return [];
        }

        return Authorizers::fields()->deniedFields($this, $user);
    }

    /**
     * The role-to-field restriction map declared on this model.
     *
     * @return array<string, list<string>>
     */
    public function getFieldsByRole(): array
    {
        return $this->fieldsByRole;
    }

    // =========================================================================
    // Accessors / Mutators
    // =========================================================================

    public function getPrimaryKey(): string
    {
        return $this->primaryKey;
    }

    /**
     * Every column of a composite primary key; empty for a single one. Read from the database, or from
     * `const COMPOSITE_KEY` on a model that declares it.
     *
     * @return list<string>
     */
    public function getCompositeKey(): array
    {
        return CompositeKey::columns($this);
    }

    /** With a composite key, the first column alone would write, or delete, every row that shares it. */
    protected function setKeysForSaveQuery($query)
    {
        return $this->wholeKey(parent::setKeysForSaveQuery($query));
    }

    protected function setKeysForSelectQuery($query)
    {
        return $this->wholeKey(parent::setKeysForSelectQuery($query));
    }

    private function wholeKey($query)
    {
        foreach ($this->getCompositeKey() as $column) {
            if ($column === $this->getKeyName()) {
                continue;
            }
            $value = $this->original[$column] ?? $this->attributes[$column] ?? null;
            if ($value === null) {
                throw new \LogicException(static::class . " has a composite key: load '{$column}' before saving or deleting it.");
            }
            $query->where($column, '=', $value);
        }

        return $query;
    }

    public function getFieldKeyUpdate(): string|int|null
    {
        return $this->fieldKeyUpdate ?? $this->getPrimaryKey();
    }

    public function getScenario(): string
    {
        return $this->scenario;
    }

    public function getRestRelations(): array
    {
        return static::RELATIONS;
    }

    public function getCacheInvalidates(): array
    {
        return static::CACHE_INVALIDATES;
    }

    // =========================================================================
    // Soft Delete Contract
    // =========================================================================

    /**
     * The soft-delete column declared on this model, or null when the model is
     * not soft-deletable. This is the single source of truth consumed by the
     * service write-path, the column-aware InteractsWithSoftDelete trait, and
     * the soft-aware validation rules.
     */
    public function getSoftDeleteColumn(): ?string
    {
        return $this->softDeleteColumn;
    }

    /**
     * Whether this model participates in the soft-delete lifecycle.
     *
     * NOTE: the boolean check itself is Laravel's native static
     * Model::isSoftDeletable() — it returns true exactly when the class uses the
     * SoftDeletes trait, which the canonical InteractsWithSoftDelete brings in.
     * It is therefore equivalent to "declared a soft-delete column" and is not
     * redeclared here (the parent method is static and final-compatible).
     * Callers may invoke it on an instance: $model->isSoftDeletable().
     *
     * @see \Illuminate\Database\Eloquent\Model::isSoftDeletable()
     * @see getSoftDeleteColumn()
     */

    public function setScenario(string $scenario): void
    {
        $this->scenario = $scenario;
    }

    // =========================================================================
    // Hierarchy Helpers
    // =========================================================================

    public function hasHierarchy(): bool
    {
        return count(get_called_class()::PARENT) > 0;
    }

    public function hasHierarchyField(): bool
    {
        return defined(static::class . '::HIERARCHY_FIELD_ID')
            && static::HIERARCHY_FIELD_ID !== null;
    }

    public function getHierarchyFieldId(): ?string
    {
        return $this->hasHierarchyField() ? static::HIERARCHY_FIELD_ID : null;
    }

    public function hierarchyParent(): ?BelongsTo
    {
        if (!$this->hasHierarchyField()) {
            return null;
        }
        return $this->belongsTo(static::class, static::HIERARCHY_FIELD_ID);
    }

    public function hierarchyChildren(): HasMany
    {
        if (!$this->hasHierarchyField()) {
            throw new \RuntimeException(
                'Cannot use hierarchyChildren() without defining HIERARCHY_FIELD_ID in ' . static::class
            );
        }
        return $this->hasMany(static::class, static::HIERARCHY_FIELD_ID);
    }

    public function isHierarchyRoot(): bool
    {
        if (!$this->hasHierarchyField()) {
            return false;
        }
        return $this->{static::HIERARCHY_FIELD_ID} === null;
    }

    public function getHierarchyAncestors(): \Illuminate\Support\Collection
    {
        $ancestors = collect();
        if (!$this->hasHierarchyField()) {
            return $ancestors;
        }
        $parent = $this->hierarchyParent;
        while ($parent !== null) {
            $ancestors->push($parent);
            $parent = $parent->hierarchyParent;
        }
        return $ancestors;
    }

    public function getHierarchyDescendants(?int $maxDepth = null, int $currentDepth = 0): \Illuminate\Support\Collection
    {
        $descendants = collect();
        if (!$this->hasHierarchyField()) {
            return $descendants;
        }
        if ($maxDepth !== null && $currentDepth >= $maxDepth) {
            return $descendants;
        }
        foreach ($this->hierarchyChildren()->get() as $child) {
            $descendants->push($child);
            $descendants = $descendants->merge(
                $child->getHierarchyDescendants($maxDepth, $currentDepth + 1)
            );
        }
        return $descendants;
    }

    // =========================================================================
    // Validation
    // =========================================================================

    protected function rules(string $scenario): array
    {
        return [];
    }

    public function self_validate(string $scenario = 'create', bool $specific = false, bool $validate_pk = true): array
    {
        $attrKeys      = array_keys($this->attributes);
        $originalsRules = $this->rules($scenario);
        $rules = array_filter($originalsRules, function ($v, $k) use ($attrKeys) {
            return in_array($k, $attrKeys) || (is_array($v)
                    ? array_search('required', $v)
                    : str_contains($v, 'required'));
        }, ARRAY_FILTER_USE_BOTH);

        if (!$validate_pk) {
            unset($rules[$this->getPrimaryKey()]);
        }
        if ($specific) {
            $rules = array_intersect_key($rules, $this->attributes);
        }

        $valid = $this->getValidationFactory()->make($this->attributes, $rules);
        return [
            'success' => !$valid->fails(),
            'errors'  => $valid->errors()->getMessages(),
            'model'   => get_called_class(),
        ];
    }

    public function save_model(array $attributes = [], string $scenario = 'create'): array
    {
        $parent = null;
        $this->setScenario($scenario);

        if (count($attributes) === 0) {
            $attributes = $this->attributes;
        }

        if (isset($attributes[$this->getPrimaryKey()]) && $scenario === 'create') {
            $this->setScenario('update');
        }

        $validate_all = $this->validate_all($attributes, $this->getScenario());
        if (!$validate_all['success']) {
            return $validate_all;
        }

        if (count(self::PARENT) > 0) {
            $parent = $this->save_parents($this->modelClass, $attributes, $this->getScenario());
        }

        if ($parent) {
            $attributes[$this->getPrimaryKey()] = $parent[$this->getPrimaryKey()];
        }

        $this->fill($attributes);
        $this->save();

        return ['success' => true, 'model' => $this->getAttributes()];
    }

    public function save_parents(mixed $attributes = null, string $scenario = 'create', bool $specific = false): mixed
    {
        $parent = null;
        if ($this->hasHierarchy()) {
            $parent_class = self::PARENT['class'];
            $parent = isset($attributes[$this->getPrimaryKey()])
                ? $parent_class::find($attributes[$this->getPrimaryKey()])
                : new $parent_class();

            $parent->fill($attributes);
            $parent->save();

            if ($parent->hasHierarchy()) {
                $parent->save_parents($parent, $attributes, $scenario, $specific);
            }
        }
        return $parent;
    }

    public function validate_all(array $attributes, string $scenario = 'create', bool $specific = false): array
    {
        $validate = [];

        if (isset($attributes[$this->getPrimaryKey()]) && $scenario === 'create') {
            $scenario = 'update';
        }

        $this->setScenario($scenario);

        if (count(self::PARENT) > 0) {
            $parent_class = self::PARENT['class'];
            $parent = isset($attributes[$this->getPrimaryKey()])
                ? $parent_class::find($attributes[$this->getPrimaryKey()])
                : new $parent_class();

            if (!$parent) {
                return ['success' => false, 'error' => 'Element not found', 'model' => $parent_class];
            }

            $validateparents = $this->parents_validate($attributes, $this->getScenario(), $specific);
            if ($validateparents) {
                $validate[] = $validateparents;
            }
        }

        $this->fill($attributes);
        $valid = $this->self_validate($this->getScenario(), $specific, false);

        if ($valid['success'] && count($validate) === 0) {
            return ['success' => true, 'error' => []];
        }

        if (!$valid['success']) {
            $validate[] = $valid;
        }

        return ['success' => false, 'errors' => $validate];
    }

    private function parents_validate(array $attributes, ?string $scenario = null, bool $specific = false): ?array
    {
        $result  = null;
        $parents = $this->get_parents($attributes, $scenario, $specific);

        foreach ($parents as $p) {
            if (count($p['errors']) > 0) {
                $result['success'] = false;
                $result['errors']  = $p['errors'];
                $result['model']   = $p['model'];
            }
        }

        return $result;
    }

    public function get_parents(?array $attributes = null, string $scenario = 'create', bool $specific = false): array
    {
        $parent_array = [];

        if ($this->hasHierarchy()) {
            $parent_class    = self::PARENT['class'];
            $parent          = new $parent_class();
            $parent->fill($attributes);
            $parent_validate = $parent->self_validate($scenario, $specific);

            if ($parent->hasHierarchy()) {
                $parent_array = $parent->get_parents($parent, $attributes, $scenario, $specific);
            }

            $parent_array[] = $parent_validate;
        }

        return $parent_array;
    }

    static public function create_model(array $params): array
    {
        if (isset($params[self::MODEL]) || array_key_exists(0, $params)) {
            return self::save_array($params[self::MODEL]);
        }

        $class_model = new self();
        $class_model->fill($params);
        return $class_model->save($params);
    }

    static public function save_array(array $attributes, string $scenario = 'create'): array
    {
        $result = ['success' => true];

        foreach ($attributes as $model) {
            $class_model = new self();
            $class_model->fill($model);
            $save = $class_model->save();

            if (!$save['success']) {
                $result['success'] = false;
            }

            $result['models'][] = $save;
        }

        return $result;
    }

    static public function update_multiple(array $params): array
    {
        $result = ['success' => true];
        $model  = new self();

        foreach ($params as $item) {
            $id    = $item[$model->getPrimaryKey()];
            $model = self::find($id);

            if (!$model) {
                continue;
            }

            $model->fill($item);
            $res = $model->save();

            $result['models'][] = $res;

            if (!$res['success']) {
                $result['success'] = false;
            }
        }

        return $result;
    }

    public function show(array $params, mixed $id): mixed
    {
        $query = $this->query();

        if (isset($params['relations'])) {
            $query = $this->relations($query, $params['relations']);
        }

        if (isset($params['select'])) {
            $query = $query->select($params['select']);
        }

        return $query->findOrFail($id);
    }

    static public function destroy_model(mixed $id): array
    {
        $model  = static::query()->findOrFail($id);
        $result = ['success' => true, 'model' => $model];

        // delete() honours soft delete when the model uses InteractsWithSoftDelete
        // (sets the soft-delete column); otherwise it performs a physical delete.
        if (!$model->delete()) {
            $result['success'] = false;
        }

        return $result;
    }

    // =========================================================================
    // MongoDB Relation Helpers
    // =========================================================================
    /**
     * Create a belongs-to relationship with MongoDB
     * @param string $related Related model class name
     * @param string|null $foreignKey Foreign key name
     * @param string|null $ownerKey Owner key name
     * @param string|null $relation Relation name
     * @return MongoBelongTo The relationship instance
     */
    public function belongsToMongo(
        string  $related,
        ?string $foreignKey = null,
        ?string $ownerKey   = null,
        ?string $relation   = null
    ): MongoBelongTo {
        if (is_null($relation)) {
            $relation = $this->guessBelongsToRelation();
        }

        $instance   = $this->newRelatedInstance($related);
        $foreignKey = $foreignKey ?? (Str::snake($relation) . '_' . $instance->getKeyName());
        $ownerKey   = $ownerKey   ?? $instance->getKeyName();

        return new MongoBelongTo($instance->newQuery(), $this, $foreignKey, $ownerKey, $relation);
    }

    /**
     * Create a has-many relationship with MongoDB
     * @param string $related Related model class name
     * @param string|null $foreignKey Foreign key name
     * @param string|null $localKey Local key name
     * @return MongoHasMany The relationship instance
     */
    public function hasManyMongo(
        string  $related,
        ?string $foreignKey = null,
        ?string $localKey   = null
    ): MongoHasMany|HasMany {
        $instance   = $this->newRelatedInstance($related);
        $foreignKey = $foreignKey ?? $this->getForeignKey();
        $localKey   = $localKey   ?? $this->getKeyName();

        return new MongoHasMany($instance->newQuery(), $this, $foreignKey, $localKey);
    }

    /**
     * Create a has-one relationship with MongoDB
     * @param string $related Related model class name
     * @param string|null $foreignKey Foreign key name
     * @param string|null $localKey Local key name
     * @return HasOneOrMany The relationship instance
     */
    public function hasOneMongo(
        string  $related,
        ?string $foreignKey = null,
        ?string $localKey   = null
    ): HasOneOrMany {
        $instance   = $this->newRelatedInstance($related);
        $foreignKey = $foreignKey ?? $this->getForeignKey();
        $localKey   = $localKey   ?? $this->getKeyName();

        return $this->newHasOne(
            $instance->newQuery(),
            $this,
            $instance->getTable() . '.' . $foreignKey,
            $localKey
        );
    }
}
