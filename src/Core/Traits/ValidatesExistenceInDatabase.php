<?php
declare(strict_types=1);
namespace Ronu\RestGenericClass\Core\Traits;

use Closure;
use Illuminate\Support\Facades\Log;
use Ronu\RestGenericClass\Core\Validation\DatabaseExistenceChecker;
use Ronu\RestGenericClass\Core\Validation\ValidationRuleSupport;

/**
 * Trait ValidatesExistenceInDatabase
 *
 * Provides reusable methods for validating array of IDs against database tables
 * with built-in caching support and comprehensive error handling.
 *
 * @package Src\Core\Traits
 */
trait ValidatesExistenceInDatabase
{
    /**
     * Cache TTL in seconds.
     * Reads from config('rest-generic-class.validation.cache_ttl'), falls back to 3600.
     *
     * @var int
     */
    protected int $validationCacheTtl = 3600;

    /**
     * Enable/disable caching for validation queries.
     * Reads from config('rest-generic-class.validation.cache_enabled'), falls back to false.
     *
     * @var bool
     */
    protected bool $enableValidationCache = false;

    /**
     * Cache key prefix for validation queries.
     * Reads from config('rest-generic-class.validation.cache_prefix'), falls back to 'validation'.
     *
     * @var string
     */
    protected string $cacheKeyPrefix = 'validation';

    /**
     * Database connection name.
     * Reads from config('rest-generic-class.validation.connection'), falls back to 'db'.
     *
     * @var string
     */
    protected string $connection = 'db';

    /**
     * Initialize validation properties from configuration.
     * Called automatically via Laravel's trait boot convention (bootTraitName).
     * Values set explicitly in the using class take precedence over config values.
     *
     * @return void
     */
    public function initializeValidatesExistenceInDatabase(): void
    {
        $this->validationCacheTtl = (int) config('rest-generic-class.validation.cache_ttl', $this->validationCacheTtl);
        $this->enableValidationCache = (bool) config('rest-generic-class.validation.cache_enabled', $this->enableValidationCache);
        $this->cacheKeyPrefix = (string) config('rest-generic-class.validation.cache_prefix', $this->cacheKeyPrefix);
        $this->connection = (string) config('rest-generic-class.validation.connection', $this->connection);
    }

    private function databaseExistenceChecker(): DatabaseExistenceChecker
    {
        return new DatabaseExistenceChecker(
            $this->connection,
            $this->validationCacheTtl,
            $this->enableValidationCache,
            $this->cacheKeyPrefix
        );
    }

    /**
     * Validate that all IDs exist in the specified table with optional conditions
     *
     * @param array<int|string> $ids Array of IDs to validate
     * @param string $table Database table name
     * @param string $column Column name to check against (default: 'id')
     * @param array<string, mixed> $additionalConditions Key-value pairs for WHERE clauses
     * @return array sucess=> bool, missing_ids => array, existing_ids => array
     *
     * @example
     * // Simple existence check
     * $this->validateIdsExistInTable([1, 2, 3], 'users');
     *
     * // With status condition
     * $this->validateIdsExistInTable([1, 2], 'users', 'id', ['status' => 'active']);
     *
     * // Multiple conditions
     * $this->validateIdsExistInTable([1, 2], 'users', 'id', [
     *     'status' => 'active',
     *     'verified' => true
     * ]);
     */
    public function validateIdsExistInTable(
        array $ids,
        string $table,
        string $column = 'id',
        array $additionalConditions = []
    ): mixed {
        // Remove duplicates and filter out null/empty values
        $ids = $this->databaseExistenceChecker()->normalizeIds($ids);

        if (empty($ids)) {
            return ['success'=>false,'error'=>'No valid IDs provided','missing_ids'=>[],'existing_ids'=>[]];
        }

        try {
            $validIds = $this->getValidIdsFromTable($table, $column, $additionalConditions, $ids);

            // Check if all requested IDs exist in valid IDs
            $missingIds = array_values(array_diff($ids, $validIds));
            $existingIds = array_values(array_intersect($ids, $validIds));
            // Every one: it used to be enough that one of them existed.
            $success = $missingIds === [];
            return ['success'=>$success,'missing_ids'=>$missingIds,'existing_ids'=>$existingIds];
        } catch (\Exception $e) {
            $this->logValidationError('validateIdsExistInTable', $table, $e);
            throw $e;
        }
    }

    /**
     * Validate IDs exist with specific status (convenience method)
     *
     * @param array<int|string> $ids Array of IDs to validate
     * @param string $table Database table name
     * @param string $status Status value to check (default: 'active')
     * @param string $statusColumn Status column name (default: 'status')
     * @return bool True if all IDs exist with the specified status
     *
     * @example
     * // Validate active roles
     * $this->validateIdsExistWithStatus([1, 2], 'roles');
     *
     * // Validate published posts
     * $this->validateIdsExistWithStatus([10, 20], 'posts', 'published', 'state');
     */
    public function validateIdsExistWithStatus(
        array $ids,
        string $table,
        string $status = 'active',
        string $statusColumn = 'status'
    ): mixed {
        return $this->validateIdsExistInTable(
            $ids,
            $table,
            'id',
            [$statusColumn => $status]
        );
    }

    /**
     * Validate IDs exist and are not soft deleted
     *
     * @param array<int|string> $ids Array of IDs to validate
     * @param string $table Database table name
     * @param string $column Column name to check (default: 'id')
     * @param array<string, mixed> $additionalConditions Key-value pairs for extra WHERE clauses
     * @param string|null $deletedAtColumn Soft-delete column to filter on. Defaults
     *        to 'deleted_at'. Pass the model's resolved column for custom columns
     *        (e.g. 'archived_at'), or null to skip soft-delete filtering entirely
     *        (e.g. when the target table is not soft-deletable).
     * @return bool True if all IDs exist and are not deleted
     *
     * @example
     * // Simple soft-delete check
     * $this->validateIdsExistNotDeleted([1, 2, 3], 'departments');
     *
     * // With additional conditions
     * $this->validateIdsExistNotDeleted([1, 2], 'users', 'id', ['tenant_id' => 5]);
     *
     * // Custom soft-delete column
     * $this->validateIdsExistNotDeleted([1, 2], 'documents', 'id', [], 'archived_at');
     */
    public function validateIdsExistNotDeleted(
        array $ids,
        string $table,
        string $column = 'id',
        array $additionalConditions = [],
        ?string $deletedAtColumn = 'deleted_at'
    ): bool {
        if (empty($ids)) {
            return true;
        }

        $ids = $this->databaseExistenceChecker()->normalizeIds($ids);

        if (empty($ids)) {
            return true;
        }

        try {
            return $this->databaseExistenceChecker()->idsExistNotDeleted(
                $ids,
                $table,
                $column,
                $additionalConditions,
                $deletedAtColumn
            );
        } catch (\Exception $e) {
            $this->logValidationError('validateIdsExistNotDeleted', $table, $e);
            return false;
        }
    }

    /**
     * Get array of IDs that don't exist in the table (for error messages)
     *
     * @param array<int|string> $ids Array of IDs to check
     * @param string $table Database table name
     * @param string $column Column name to check (default: 'id')
     * @param array<string, mixed> $additionalConditions Key-value pairs for WHERE clauses
     * @return array<int|string> Array of missing IDs
     *
     * @example
     * $missing = $this->getMissingIds([1, 2, 999], 'roles', 'id', ['status' => 'active']);
     * // Returns: [999]
     *
     * if (!empty($missing)) {
     *     $this->errorMessage = 'Invalid role IDs: ' . implode(', ', $missing);
     * }
     */
    public function getMissingIds(
        array $ids,
        string $table,
        string $column = 'id',
        array $additionalConditions = []
    ): array {
        if (empty($ids)) {
            return [];
        }

        $ids = $this->databaseExistenceChecker()->normalizeIds($ids);

        if (empty($ids)) {
            return [];
        }

        try {
            $validIds = $this->getValidIdsFromTable($table, $column, $additionalConditions, $ids);

            return array_values(array_diff($ids, $validIds));
        } catch (\Exception $e) {
            $this->logValidationError('getMissingIds', $table, $e);
            return $ids; // Return all IDs as missing on error
        }
    }

    /**
     * Validate IDs using a custom query callback
     *
     * @param array<int|string> $ids Array of IDs to validate
     * @param Closure $queryCallback Callback that receives query builder and returns modified query
     * @param string $column Column name to check (default: 'id')
     * @param array<string, mixed> $additionalConditions Key-value pairs for extra WHERE clauses applied after the callback
     * @return bool True if all IDs pass the custom validation
     *
     * @example
     * $this->validateIdsWithCustomQuery([1, 2], function($query) {
     *     return $query->where('price', '>', 100)
     *                  ->where('stock', '>', 0);
     * });
     *
     * // With additional conditions
     * $this->validateIdsWithCustomQuery([1, 2], function($query) {
     *     return $query->from('products')->where('active', true);
     * }, 'id', ['warehouse_id' => 7]);
     */
    public function validateIdsWithCustomQuery(
        array $ids,
        Closure $queryCallback,
        string $column = 'id',
        array $additionalConditions = []
    ): bool {
        if (empty($ids)) {
            return true;
        }

        $ids = $this->databaseExistenceChecker()->normalizeIds($ids);

        if (empty($ids)) {
            return true;
        }

        try {
            return $this->databaseExistenceChecker()->idsExistWithCustomQuery(
                $ids,
                $queryCallback,
                $column,
                $additionalConditions
            );
        } catch (\Exception $e) {
            $this->logValidationError('validateIdsWithCustomQuery', 'custom_query', $e);
            return false;
        }
    }

    /**
     * Validate IDs exist with multiple status values (OR condition)
     *
     * @param array<int|string> $ids Array of IDs to validate
     * @param string $table Database table name
     * @param array<string> $statuses Array of acceptable status values
     * @param string $statusColumn Status column name (default: 'status')
     * @param array<string, mixed> $additionalConditions Key-value pairs for extra WHERE clauses
     * @return bool True if all IDs exist with any of the specified statuses
     *
     * @example
     * // Validate users that are either 'active' or 'pending'
     * $this->validateIdsExistWithAnyStatus([1, 2], 'users', ['active', 'pending']);
     *
     * // With additional conditions
     * $this->validateIdsExistWithAnyStatus([1, 2], 'users', ['active', 'pending'], 'status', ['tenant_id' => 3]);
     */
    public function validateIdsExistWithAnyStatus(
        array $ids,
        string $table,
        array $statuses,
        string $statusColumn = 'status',
        array $additionalConditions = []
    ): bool {
        if (empty($ids) || empty($statuses)) {
            return empty($ids); // True if no IDs to validate
        }

        $ids = $this->databaseExistenceChecker()->normalizeIds($ids);

        if (empty($ids)) {
            return true;
        }

        try {
            return $this->databaseExistenceChecker()->idsExistWithAnyStatus(
                $ids,
                $table,
                $statuses,
                $statusColumn,
                $additionalConditions
            );
        } catch (\Exception $e) {
            $this->logValidationError('validateIdsExistWithAnyStatus', $table, $e);
            return false;
        }
    }

    /**
     * Validate IDs with date range conditions
     *
     * @param array<int|string> $ids Array of IDs to validate
     * @param string $table Database table name
     * @param string $dateColumn Date column name
     * @param string|null $startDate Start date (inclusive)
     * @param string|null $endDate End date (inclusive)
     * @param array<string, mixed> $additionalConditions Additional WHERE conditions
     * @return bool True if all IDs exist within the date range
     *
     * @example
     * // Validate orders created in the last 30 days
     * $this->validateIdsExistWithDateRange(
     *     [1, 2, 3],
     *     'orders',
     *     'created_at',
     *     now()->subDays(30)->toDateString(),
     *     now()->toDateString()
     * );
     */
    public function validateIdsExistWithDateRange(
        array $ids,
        string $table,
        string $dateColumn,
        ?string $startDate = null,
        ?string $endDate = null,
        array $additionalConditions = []
    ): bool {
        if (empty($ids)) {
            return true;
        }

        $ids = $this->databaseExistenceChecker()->normalizeIds($ids);

        if (empty($ids)) {
            return true;
        }

        try {
            return $this->databaseExistenceChecker()->idsExistWithDateRange(
                $ids,
                $table,
                $dateColumn,
                $startDate,
                $endDate,
                $additionalConditions
            );
        } catch (\Exception $e) {
            $this->logValidationError('validateIdsExistWithDateRange', $table, $e);
            return false;
        }
    }

    /**
     * Get valid IDs from table with caching support
     *
     * @param string $table Database table name
     * @param string $column Column name to retrieve
     * @param array<string, mixed> $conditions WHERE conditions
     * @param array<int|string>|null $ids Only look for these
     * @return array<int|string> Array of valid IDs
     */
    private function getValidIdsFromTable(
        string $table,
        string $column = 'id',
        array $conditions = [],
        ?array $ids = null
    ): array {
        return $this->databaseExistenceChecker()->getValidIdsFromTable($table, $column, $conditions, $ids);
    }

    /**
     * Clear validation cache for specific table
     *
     * @param string $table Table name
     * @return bool True if cache was cleared successfully
     */
    public function clearValidationCache(string $table): bool
    {
        try {
            return $this->databaseExistenceChecker()->clearValidationCache($table);
        } catch (\Exception $e) {
            $this->logValidationError('clearValidationCache', $table, $e);
            return false;
        }
    }

    /**
     * Clear all validation cache
     *
     * @return bool True if cache was cleared successfully
     */
    protected function clearAllValidationCache(): bool
    {
        try {
            return $this->databaseExistenceChecker()->clearAllValidationCache();
        } catch (\Exception $e) {
            Log::error('Failed to clear all validation cache', [
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);

            return false;
        }
    }

    /**
     * Set validation cache TTL
     *
     * @param int $seconds Cache TTL in seconds
     * @return self
     */
    protected function setValidationCacheTtl(int $seconds): self
    {
        $this->validationCacheTtl = $seconds;
        return $this;
    }

    /**
     * Enable validation caching
     *
     * @return self
     */
    protected function enableValidationCaching(): self
    {
        $this->enableValidationCache = true;
        return $this;
    }

    /**
     * Disable validation caching
     *
     * @return self
     */
    protected function disableValidationCaching(): self
    {
        $this->enableValidationCache = false;
        return $this;
    }

    /**
     * Extract IDs from a mixed array that may contain:
     * - Plain scalar values (int/string): [24, 23]
     * - Associative arrays with an ID key: [{"id": 19, "name": "..."}, {"id": 20, "name": "..."}]
     * - Objects with an ID property
     *
     * This allows validation rules to accept both formats:
     *   "addresses": [24, 23]
     *   "addresses": [{"id": 19, "first_name": "Miguelito", ...}, {"id": 20, ...}]
     *
     * Uses a single pass (array_map) — no N+1 queries involved.
     *
     * @param array $items The input array (scalars, arrays, or objects)
     * @param string $key The key/property to extract when items are arrays/objects (default: 'id')
     * @return array<int|string> Flat array of extracted IDs, deduplicated and filtered
     */
    public function extractIds(array $items, string $key = 'id'): array
    {
        return ValidationRuleSupport::extractIds($items, $key);
    }

    /**
     * Build a human-readable conditions string for error messages.
     *
     * Returns an empty string when no conditions are present so that
     * existing error messages are not altered.
     *
     * @param array<string, mixed> $conditions Key-value pairs of additional WHERE conditions
     * @return string  e.g. '' or ' (conditions: parent_id=5, status=active)'
     */
    protected function buildConditionsMessage(array $conditions): string
    {
        return ValidationRuleSupport::buildConditionsMessage($conditions);
    }

    /**
     * Log validation error
     *
     * @param string $method Method name where error occurred
     * @param string $table Table name
     * @param \Exception $exception Exception instance
     * @return void
     */
    private function logValidationError(string $method, string $table, \Exception $exception): void
    {
        Log::error('Database validation error', [
            'method' => $method,
            'table' => $table,
            'error' => $exception->getMessage(),
            'trace' => $exception->getTraceAsString(),
        ]);
    }
}
