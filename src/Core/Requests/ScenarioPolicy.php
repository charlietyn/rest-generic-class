<?php

namespace Ronu\RestGenericClass\Core\Requests;

use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Which validation scenario a request may name in `_scenario`.
 *
 * The scenario decides the rules, so a client that picks any of them turns the validation off: every rules
 * file has an empty `none`, and often an empty `sync` or `detach`.
 *
 * - The route (`inject:_scenario=…`) always wins and is not checked.
 * - `actionValidate` writes nothing: any scenario of the rules file, and `_specific`, are accepted. Form
 *   fields are validated one by one that way.
 * - Anywhere else, only the scenarios of the action below, plus `validation.client_scenarios`.
 */
class ScenarioPolicy
{
    private const BY_ACTION = [
        'store' => ['create', 'bulk_create'],
        'update' => ['update'],
        'updateMultiple' => ['bulk_update'],
        'destroy' => ['delete'],
        'deleteById' => ['delete', 'bulk_delete'],
        'createRelation' => ['create', 'bulk_create'],
        'updateRelation' => ['update', 'bulk_update'],
        'deleteRelation' => ['delete', 'bulk_delete'],
        'attachRelation' => ['attach', 'bulk_attach', 'sync', 'toggle'],
        'detachRelation' => ['detach', 'bulk_detach'],
        'updatePivotRelation' => ['update_pivot', 'bulk_update_pivot'],
    ];

    /** For an action of the project's own. */
    private const BY_METHOD = [
        'POST' => ['create', 'bulk_create'],
        'PUT' => ['update', 'bulk_update'],
        'PATCH' => ['update', 'bulk_update'],
        'DELETE' => ['delete', 'bulk_delete'],
    ];

    /** The scenario the request names, `null` when it names none; 400 when the client may not choose it. */
    public static function requested(Request $request): ?string
    {
        $injected = $request->attributes->get('_scenario');
        if (is_string($injected) && $injected !== '') {
            return $injected;
        }

        $scenario = $request->all()['_scenario'] ?? null;
        if (!$scenario) {
            return null;
        }
        if (!is_string($scenario)) {
            throw new HttpException(400, '_scenario: expected a scenario name.');
        }
        if (self::isDryRun($request)) {
            return $scenario;
        }

        $allowed = array_merge(
            self::BY_ACTION[self::action($request)] ?? self::BY_METHOD[$request->method()] ?? [],
            (array) config('rest-generic-class.validation.client_scenarios', [])
        );
        if (!in_array($scenario, $allowed, true)) {
            throw new HttpException(400, "Scenario '{$scenario}' cannot be chosen by the client on this endpoint.");
        }

        return $scenario;
    }

    /** Whether `_specific` (validate only the keys that were sent) counts for this request. */
    public static function allowsSpecific(Request $request): bool
    {
        return self::isDryRun($request) || (bool) config('rest-generic-class.validation.allow_specific', false);
    }

    private static function isDryRun(Request $request): bool
    {
        return self::action($request) === 'actionValidate';
    }

    private static function action(Request $request): ?string
    {
        $route = $request->route();

        return $route instanceof \Illuminate\Routing\Route ? $route->getActionMethod() : null;
    }
}
