<?php

namespace Ronu\RestGenericClass\Core\Services\Support;

use Closure;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\HttpException;

class PivotMutationCoordinator
{
    private Closure $resolveConfig;
    private Closure $assertManyToMany;
    private Closure $resolveParent;
    private Closure $resolveMutationParentAndRelatedId;
    private Closure $extractData;
    private Closure $executeMutation;
    private Closure $isBulkScenario;

    public function __construct(
        callable $resolveConfig,
        callable $assertManyToMany,
        callable $resolveParent,
        callable $resolveMutationParentAndRelatedId,
        callable $extractData,
        callable $executeMutation,
        callable $isBulkScenario
    ) {
        $this->resolveConfig = Closure::fromCallable($resolveConfig);
        $this->assertManyToMany = Closure::fromCallable($assertManyToMany);
        $this->resolveParent = Closure::fromCallable($resolveParent);
        $this->resolveMutationParentAndRelatedId = Closure::fromCallable($resolveMutationParentAndRelatedId);
        $this->extractData = Closure::fromCallable($extractData);
        $this->executeMutation = Closure::fromCallable($executeMutation);
        $this->isBulkScenario = Closure::fromCallable($isBulkScenario);
    }

    public function attach(Request $request, mixed $parentId = null): JsonResponse
    {
        $config = ($this->resolveConfig)($request->get('_relation'));
        ($this->assertManyToMany)($config, 'attachRelation');

        $parent = ($this->resolveParent)($config, $parentId);
        $data = ($this->extractData)($request, $config);
        $scenario = $request->get('_scenario', 'attach');
        $relatedKey = $config['relatedKey'];
        $allowedPivotCols = $config['mutation']['pivotColumns'] ?? [];

        return ($this->executeMutation)($request, function () use ($parent, $config, $data, $scenario, $relatedKey, $allowedPivotCols) {
            $relationship = $parent->{$config['relationship']}();

            return match (true) {
                str_contains($scenario, 'sync') => $this->processSyncAttach($relationship, $data, $relatedKey, $allowedPivotCols),
                str_contains($scenario, 'toggle') => $this->processToggleAttach($relationship, $data, $relatedKey, $allowedPivotCols),
                str_contains($scenario, 'bulk') => $this->processBulkAttach($relationship, $data, $relatedKey, $allowedPivotCols),
                default => $this->processSingleAttach($relationship, $data, $relatedKey, $allowedPivotCols),
            };
        });
    }

    public function detach(Request $request, mixed $parentIdOrRelatedId = null, mixed $relatedId = null): JsonResponse
    {
        $config = ($this->resolveConfig)($request->get('_relation'));
        ($this->assertManyToMany)($config, 'detachRelation');

        $bulk = ($this->isBulkScenario)($request);

        [$parent, $relatedId] = ($this->resolveMutationParentAndRelatedId)(
            $config,
            $bulk,
            $parentIdOrRelatedId,
            $relatedId
        );

        $data = ($this->extractData)($request, $config);

        return ($this->executeMutation)($request, function () use ($parent, $config, $data, $bulk, $relatedId) {
            $relationship = $parent->{$config['relationship']}();

            return ['detached' => $relationship->detach($bulk ? $data : $relatedId)];
        });
    }

    public function updatePivot(Request $request, mixed $parentIdOrRelatedId = null, mixed $relatedId = null): JsonResponse
    {
        $config = ($this->resolveConfig)($request->get('_relation'));
        ($this->assertManyToMany)($config, 'updatePivotRelation');

        $bulk = ($this->isBulkScenario)($request);
        $relatedKey = $config['relatedKey'];
        $allowedPivotCols = $config['mutation']['pivotColumns'] ?? [];

        [$parent, $relatedId] = ($this->resolveMutationParentAndRelatedId)(
            $config,
            $bulk,
            $parentIdOrRelatedId,
            $relatedId
        );

        $data = ($this->extractData)($request, $config);

        return ($this->executeMutation)($request, function () use ($parent, $config, $data, $bulk, $relatedId, $relatedKey, $allowedPivotCols) {
            // A new relation each time: `find` adds its condition to the relation it is called on, so the second
            // record of a bulk update was looked for among the ones with the id of the first.
            $update = function (mixed $id, array $pivotData) use ($parent, $config, $allowedPivotCols): mixed {
                $pivotData = $this->declared($pivotData, $allowedPivotCols);
                if ($pivotData !== []) {
                    $parent->{$config['relationship']}()->updateExistingPivot($id, $pivotData);
                }
                return $parent->{$config['relationship']}()->find($id);
            };

            if ($bulk) {
                $results = [];
                foreach ($data as $item) {
                    [$id, $pivotData] = $this->split($item, $relatedKey);
                    $results[] = $update($id, $pivotData);
                }
                return $results;
            }

            unset($data[$relatedKey], $data['id']);
            return $update($relatedId, $data);
        });
    }

    /** @return array{0: mixed, 1: array} the related id of an item and what it says about the pivot */
    private function split(mixed $item, string $relatedKey): array
    {
        if (!is_array($item)) {
            $id = $item;
            $item = [];
        } else {
            $id = $item[$relatedKey] ?? $item['id'] ?? null;
            unset($item[$relatedKey], $item['id']);
        }
        if (!is_scalar($id) || is_bool($id) || $id === '') {
            throw new HttpException(400, "Every item needs the id of the related record in '{$relatedKey}'.");
        }

        return [$id, $item];
    }

    /** Only the pivot columns that the relation declares, if it declares any. */
    private function declared(array $pivotData, array $allowedPivotCols): array
    {
        return empty($allowedPivotCols) ? $pivotData : array_intersect_key($pivotData, array_flip($allowedPivotCols));
    }

    private function processSingleAttach(BelongsToMany $relationship, array $data, string $relatedKey, array $allowedPivotCols = []): array
    {
        [$id, $pivotData] = $this->split($data, $relatedKey);

        $relationship->attach($id, $this->declared($pivotData, $allowedPivotCols));
        return ['attached' => [$id]];
    }

    private function processBulkAttach(BelongsToMany $relationship, array $data, string $relatedKey, array $allowedPivotCols = []): array
    {
        $pivotMap = $this->buildPivotMap($data, $relatedKey, $allowedPivotCols);

        // One insert for each set of columns: rows with different ones do not fit in the same statement.
        $batches = [];
        foreach ($pivotMap as $id => $pivotData) {
            ksort($pivotData);
            $batches[implode(',', array_keys($pivotData))][$id] = $pivotData;
        }
        foreach ($batches as $batch) {
            $relationship->attach($batch);
        }

        return ['attached' => array_keys($pivotMap)];
    }

    private function processSyncAttach(BelongsToMany $relationship, array $data, string $relatedKey, array $allowedPivotCols = []): array
    {
        $result = $relationship->sync($this->buildPivotMap($data, $relatedKey, $allowedPivotCols));

        return [
            'attached' => array_values($result['attached']),
            'detached' => array_values($result['detached']),
            'updated' => array_values($result['updated']),
        ];
    }

    private function processToggleAttach(BelongsToMany $relationship, array $data, string $relatedKey, array $allowedPivotCols = []): array
    {
        $result = $relationship->toggle($this->buildPivotMap($data, $relatedKey, $allowedPivotCols));

        return [
            'attached' => array_values($result['attached']),
            'detached' => array_values($result['detached']),
        ];
    }

    /** @return array<int|string, array> pivot columns by related id, from a list of ids or items, or from such a map */
    private function buildPivotMap(array $data, string $relatedKey, array $allowedPivotCols = []): array
    {
        $map = [];
        foreach ($data as $key => $item) {
            [$id, $pivotData] = array_is_list($data) ? $this->split($item, $relatedKey) : [$key, is_array($item) ? $item : []];
            $map[$id] = $this->declared($pivotData, $allowedPivotCols);
        }

        return $map;
    }
}
