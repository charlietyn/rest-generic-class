<?php

namespace Ronu\RestGenericClass\Tests\Unit;

use Illuminate\Config\Repository as ConfigRepository;
use Illuminate\Container\Container;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Events\Dispatcher;
use Illuminate\Support\Facades\Facade;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Ronu\RestGenericClass\Core\Services\BaseService;
use Ronu\RestGenericClass\Core\Services\Support\OperFilterPipeline;
use Ronu\RestGenericClass\Core\Services\Support\RelationResolver;
use Ronu\RestGenericClass\Core\Traits\HasDynamicFilter;
use Ronu\RestGenericClass\Tests\Unit\Fixtures\OperLog;
use Symfony\Component\HttpKernel\Exception\HttpException;

require_once __DIR__ . '/Fixtures/OperListModels.php';

/**
 * v3.2.0: groups and relation nodes inside an `and` / `or` list, and the dot form
 * `relation.field|op|value`, so a global search can OR own columns with relation columns.
 *
 * The dataset is the pilot's (audit.system_logs, 11 rows of user 1) plus one log of a
 * soft-deleted user whose email contains "login": it must never be found through the relation.
 *
 * SQLite by default. Against PostgreSQL: RGC_OPER_DRIVER=pgsql RGC_OPER_DATABASE=…_test
 * (RGC_OPER_HOST / PORT / USER / PASSWORD), where `ilike` is used instead of `like`.
 */
final class OperListRelationsTest extends TestCase
{
    private const TABLES = ['oper_system_logs', 'oper_users', 'oper_roles'];

    private Capsule $db;
    private Container $previousContainer;
    private mixed $previousResolver;
    private mixed $previousDispatcher;
    private mixed $previousFacade;
    private int $depth = 0;
    private int $conditionCount = 0;

    protected function setUp(): void
    {
        parent::setUp();

        $this->previousContainer = Container::getInstance();
        $this->previousResolver = Model::getConnectionResolver();
        $this->previousDispatcher = Model::getEventDispatcher();
        $this->previousFacade = Facade::getFacadeApplication();

        $container = new Container();
        $container->instance('config', new ConfigRepository([
            'rest-generic-class' => [
                'cache' => ['enabled' => false],
                'filtering' => ['max_depth' => 5, 'max_conditions' => 100, 'strict_relations' => true],
            ],
        ]));
        $container->instance('log', new class {
            public function channel(...$args): static { return $this; }
            public function __call(string $method, array $args): void {}
        });
        Container::setInstance($container);
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication($container);

        $driver = getenv('RGC_OPER_DRIVER') ?: 'sqlite';
        $database = getenv('RGC_OPER_DATABASE') ?: 'rgc_oper_test';
        if ($driver !== 'sqlite' && !str_ends_with($database, '_test')) {
            throw new \RuntimeException('Oper integration database must end in _test.');
        }

        $this->db = new Capsule($container);
        $this->db->addConnection($driver === 'sqlite'
            ? ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']
            : ['driver' => $driver, 'host' => getenv('RGC_OPER_HOST') ?: '127.0.0.1',
                'port' => getenv('RGC_OPER_PORT') ?: ($driver === 'pgsql' ? 5432 : 3306),
                'database' => $database, 'username' => getenv('RGC_OPER_USER') ?: 'rgc',
                'password' => getenv('RGC_OPER_PASSWORD') ?: '', 'prefix' => '']);
        $this->db->setEventDispatcher(new Dispatcher($container));
        $this->db->setAsGlobal();
        $this->db->bootEloquent();
        $container->instance('db', $this->db->getDatabaseManager());

        $this->schema();
        $this->seed();
    }

    protected function tearDown(): void
    {
        foreach (self::TABLES as $table) {
            $this->db->getConnection()->getSchemaBuilder()->dropIfExists($table);
        }
        $this->db->getConnection()->disconnect();
        if ($this->previousResolver) { Model::setConnectionResolver($this->previousResolver); }
        else { Model::unsetConnectionResolver(); }
        if ($this->previousDispatcher) { Model::setEventDispatcher($this->previousDispatcher); }
        else { Model::unsetEventDispatcher(); }
        Container::setInstance($this->previousContainer);
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication($this->previousFacade);

        parent::tearDown();
    }

    private function schema(): void
    {
        $schema = $this->db->getConnection()->getSchemaBuilder();
        foreach (self::TABLES as $table) {
            $schema->dropIfExists($table);
        }
        $schema->create('oper_roles', function ($t) {
            $t->integer('id')->primary();
            $t->string('name');
        });
        $schema->create('oper_users', function ($t) {
            $t->integer('id')->primary();
            $t->integer('role_id')->nullable();
            $t->string('email');
            $t->string('password')->nullable();
            $t->softDeletes();
        });
        $schema->create('oper_system_logs', function ($t) {
            $t->integer('id')->primary();
            $t->integer('user_id')->nullable();
            $t->integer('role_id')->nullable();
            $t->string('action');
            $t->string('ip_address')->nullable();
            $t->softDeletes();
        });
    }

    private function seed(): void
    {
        $this->db->table('oper_roles')->insert([['id' => 1, 'name' => 'admin']]);
        $this->db->table('oper_users')->insert([
            ['id' => 1, 'role_id' => 1, 'email' => 'admin@eros.test', 'password' => 'secret', 'deleted_at' => null],
            ['id' => 2, 'role_id' => 1, 'email' => 'login-ghost@eros.test', 'password' => 'secret', 'deleted_at' => '2026-01-01 00:00:00'],
        ]);

        $actions = array_merge(
            array_fill(0, 4, 'http.admin.auth.login'),
            array_fill(0, 4, 'auth.login'),
            array_fill(0, 3, 'http.admin.auth.logout'),
        );
        $rows = [];
        foreach ($actions as $i => $action) {
            $rows[] = ['id' => $i + 1, 'user_id' => 1, 'role_id' => 1, 'action' => $action, 'ip_address' => '10.0.0.' . ($i + 1), 'deleted_at' => null];
        }
        // A log of the soft-deleted user: its email contains "login", its action does not.
        $rows[] = ['id' => 12, 'user_id' => 2, 'role_id' => 1, 'action' => 'profile.update', 'ip_address' => '10.0.0.12', 'deleted_at' => null];
        $this->db->table('oper_system_logs')->insert($rows);
    }

    // -------------------------------------------------------------------------
    // the pilot's cases, measured on data
    // -------------------------------------------------------------------------

    public static function pilotCases(): array
    {
        return [
            'A own columns OR' => [['or' => ['action|LIKE|%login%', 'ip_address|LIKE|%login%']], 8],
            'B relation only' => [['user' => ['or' => ['email|LIKE|%admi%']]], 11],
            'C list AND sibling relation (unchanged)' => [['or' => ['action|LIKE|%login%', 'ip_address|LIKE|%login%'], 'user' => ['or' => ['email|LIKE|%login%']]], 0],
            'D relation node in or list' => [['or' => ['action|LIKE|%login%', ['user' => ['or' => ['email|LIKE|%login%']]]]], 8],
            'E dot form in or list' => [['or' => ['action|LIKE|%login%', 'user.email|LIKE|%login%']], 8],
            'E dot form, found by email' => [['or' => ['action|LIKE|%admi%', 'user.email|LIKE|%admi%']], 11],
            'E dot form, nothing matches' => [['or' => ['action|LIKE|%zzz%', 'user.email|LIKE|%zzz%']], 0],
            'dot form in and list' => [['and' => ['action|LIKE|%logout%', 'user.email|LIKE|%admi%']], 3],
            'two-hop dot form' => [['or' => ['action|LIKE|%zzz%', 'user.role.name|=|admin']], 11],
            'group inside a list' => [['or' => ['action|=|auth.login', ['and' => ['action|LIKE|%logout%', 'ip_address|=|10.0.0.9']]]], 5],
            'mixed node inside a list' => [['or' => ['action|=|auth.login', ['and' => ['action|LIKE|%logout%'], 'user' => ['and' => ['email|LIKE|%admi%']]]]], 7],
            'own-table qualified column is not a relation' => [['or' => ['oper_system_logs.action|=|auth.login', 'user.email|LIKE|%zzz%']], 4],
            'legacy object group' => [['or' => ['and' => ['action|LIKE|%logout%', 'ip_address|=|10.0.0.9']]], 1],
        ];
    }

    #[DataProvider('pilotCases')]
    public function testPilotCasesReturnTheExpectedRows(array $oper, int $expected): void
    {
        $oper = $this->forDriver($oper);

        $this->assertSame($expected, $this->apply($oper)->count());
    }

    public function testTheServiceWiresTheDotFormThroughTheRequestPath(): void
    {
        $oper = $this->forDriver(['or' => ['action|LIKE|%login%', 'user.email|LIKE|%login%']]);

        $result = (new BaseService(OperLog::class))->list_all(['oper' => json_encode($oper)], false);

        $this->assertCount(8, $result);
    }

    // -------------------------------------------------------------------------
    // the SQL
    // -------------------------------------------------------------------------

    public function testOrListWithRelationNodeUsesOrWhereHas(): void
    {
        $query = $this->apply(['or' => ['action|like|%login%', ['user' => ['or' => ['email|like|%login%']]]]]);

        $this->assertSame(
            'select * from "oper_system_logs" where ("oper_system_logs"."action" like ? or exists '
            . '(select * from "oper_users" where "oper_system_logs"."user_id" = "oper_users"."id" '
            . 'and ("oper_users"."email" like ?) and "oper_users"."deleted_at" is null)) '
            . 'and "oper_system_logs"."deleted_at" is null',
            $this->sql($query)
        );
        $this->assertSame(['%login%', '%login%'], $query->getBindings());
    }

    public function testDotFormInAnOrListIsTheSameRelationNode(): void
    {
        $dot = $this->apply(['or' => ['action|like|%login%', 'user.email|like|%login%']]);
        $node = $this->apply(['or' => ['action|like|%login%', ['user' => ['and' => ['email|like|%login%']]]]]);

        $this->assertSame($this->sql($node), $this->sql($dot));
        $this->assertSame($node->getBindings(), $dot->getBindings());
        $this->assertStringContainsString(' or exists (', $this->sql($dot));
    }

    public function testAndListWithRelationNodeUsesWhereHas(): void
    {
        $query = $this->apply(['and' => ['action|=|auth.login', 'user.email|like|%admi%']]);

        $this->assertSame(
            'select * from "oper_system_logs" where ("oper_system_logs"."action" = ? and exists '
            . '(select * from "oper_users" where "oper_system_logs"."user_id" = "oper_users"."id" '
            . 'and ("oper_users"."email" like ?) and "oper_users"."deleted_at" is null)) '
            . 'and "oper_system_logs"."deleted_at" is null',
            $this->sql($query)
        );
        $this->assertSame(['auth.login', '%admi%'], $query->getBindings());
    }

    public function testCaseCStillJoinsTheListAndTheSiblingRelationWithAnd(): void
    {
        $query = $this->apply([
            'or' => ['action|like|%login%', 'ip_address|like|%login%'],
            'user' => ['or' => ['email|like|%login%']],
        ]);

        $this->assertSame(
            'select * from "oper_system_logs" where ("oper_system_logs"."action" like ? or "oper_system_logs"."ip_address" like ?) '
            . 'and exists (select * from "oper_users" where "oper_system_logs"."user_id" = "oper_users"."id" '
            . 'and ("oper_users"."email" like ?) and "oper_users"."deleted_at" is null) '
            . 'and "oper_system_logs"."deleted_at" is null',
            $this->sql($query)
        );
    }

    public function testGroupsInsideAListAreParenthesisedWithTheListBoolean(): void
    {
        $query = $this->apply(['or' => ['action|=|a', ['and' => ['action|=|b', 'ip_address|=|c']], ['or' => ['action|=|d', 'action|=|e']]]]);

        $this->assertSame(
            'select * from "oper_system_logs" where ("oper_system_logs"."action" = ? '
            . 'or ("oper_system_logs"."action" = ? and "oper_system_logs"."ip_address" = ?) '
            . 'or ("oper_system_logs"."action" = ? or "oper_system_logs"."action" = ?)) '
            . 'and "oper_system_logs"."deleted_at" is null',
            $this->sql($query)
        );
        $this->assertSame(['a', 'b', 'c', 'd', 'e'], $query->getBindings());
    }

    public function testRelationNodeKeysKeepTheirAndMeaningInsideAnOrList(): void
    {
        // The node is OR-ed with its siblings; its own keys (a list and a nested relation) are AND-ed.
        $query = $this->apply(['or' => ['action|=|x', ['user' => ['and' => ['email|like|%admi%'], 'role' => ['and' => ['name|=|admin']]]]]]);
        $sql = $this->sql($query);

        $this->assertStringContainsString('and ("oper_users"."email" like ?) and exists (select * from "oper_roles"', $sql);
        $this->assertSame(11, $query->count());
    }

    // -------------------------------------------------------------------------
    // the same protections
    // -------------------------------------------------------------------------

    public static function refusedLists(): array
    {
        return [
            'relation not allowed (dot form)' => [['or' => ['action|=|x', 'nousuario.email|like|%x%']], "Column 'nousuario.email' does not exist on oper_system_logs."],
            'method but not an allowed relation (dot form)' => [['or' => ['action|=|x', 'role.name|=|admin']], "Column 'role.name' does not exist on oper_system_logs."],
            'relation not allowed (node)' => [['or' => ['action|=|x', ['role' => ['and' => ['name|=|admin']]]]], "Relation 'role' is not allowed for filtering"],
            'hidden column of the related model (dot form)' => [['or' => ['action|=|x', 'user.password|like|%x%']], "Column 'password' of OperLogUser cannot be used to filter."],
            'hidden column of the related model (node)' => [['or' => ['action|=|x', ['user' => ['or' => ['password|like|%x%']]]]], "Column 'password' of OperLogUser cannot be used to filter."],
            'unknown column of the related model' => [['or' => ['action|=|x', 'user.nope|=|1']], "Column 'nope' does not exist on oper_users."],
            'invalid operator in the dot form' => [['or' => ['user.email|nope|x']], 'The nope value is not a valid operator.'],
            'a number in the list' => [['or' => ['action|=|x', 5]], "a relation node ({\"user\": {\"and\": [\"email|ilike|%x%\"]}})"],
            'a group whose value is not a list' => [['or' => ['action|=|x', ['and' => 'action|=|y']]], "Logical operator 'and' must have array value."],
            'a list in the list' => [['or' => ['action|=|x', ['action|=|y']]], 'Invalid condition format'],
        ];
    }

    #[DataProvider('refusedLists')]
    public function testRefusedListsAreA400(array $oper, string $message): void
    {
        try {
            $this->apply($oper)->get();
            $this->fail('Expected a 400.');
        } catch (HttpException $e) {
            $this->assertSame(400, $e->getStatusCode());
            $this->assertStringContainsString($message, $e->getMessage());
        }
    }

    public function testRelationNodeInsideAListCountsForMaxDepth(): void
    {
        config()->set('rest-generic-class.filtering.max_depth', 2);

        // or list (1) → user (2): fine.
        $this->assertSame(11, $this->apply(['or' => ['user.email|like|%admi%']])->count());

        // or list (1) → user (2) → role (3): exceeded.
        $this->expectException(HttpException::class);
        $this->expectExceptionMessage('Maximum nesting depth (2) exceeded.');
        $this->apply(['or' => ['user.role.name|=|admin']]);
    }

    public function testRelationNodeInsideANestedGroupCountsTheGroupLevel(): void
    {
        config()->set('rest-generic-class.filtering.max_depth', 2);

        // or list (1) → group (2) → user (3): exceeded, the group level is counted.
        $this->expectException(HttpException::class);
        $this->expectExceptionMessage('Maximum nesting depth (2) exceeded.');
        $this->apply(['or' => [['and' => ['action|=|x', 'user.email|like|%x%']]]]);
    }

    public function testNestedConditionsCountForMaxConditions(): void
    {
        config()->set('rest-generic-class.filtering.max_conditions', 3);

        // 1 + 2 (group) = 3: fine.
        $this->apply(['or' => ['action|=|a', ['and' => ['action|=|b', 'action|=|c']]]]);

        $this->conditionCount = 0;
        // 1 + 2 (group) + 1 (relation) = 4: exceeded.
        $this->expectException(HttpException::class);
        $this->expectExceptionMessage('Maximum conditions (3) exceeded.');
        $this->apply(['or' => ['action|=|a', ['and' => ['action|=|b', 'action|=|c']], 'user.email|=|x']]);
    }

    public function testRelationConditionsAreCountedOnce(): void
    {
        $this->apply(['or' => ['action|=|a', 'user.email|=|x', ['user' => ['and' => ['email|=|y', 'email|=|z']]]]]);

        $this->assertSame(4, $this->conditionCount);
        $this->assertSame(0, $this->depth);
    }

    // -------------------------------------------------------------------------

    private function apply(array $oper): Builder
    {
        return $this->pipeline()->apply(OperLog::query(), $oper, 'and', OperLog::class, OperLog::class);
    }

    /** The SQL without PostgreSQL's `::text` cast of a `like` column, so it reads the same on both drivers. */
    private function sql(Builder $query): string
    {
        return str_replace('::text', '', $query->toSql());
    }

    /** `LIKE` in the cases above is `ilike` on PostgreSQL (case-insensitive there only), `like` elsewhere. */
    private function forDriver(array $oper): array
    {
        $like = $this->db->getConnection()->getDriverName() === 'pgsql' ? 'ilike' : 'like';
        array_walk_recursive($oper, function (&$value) use ($like) {
            if (is_string($value)) {
                $value = str_replace('|LIKE|', "|{$like}|", $value);
            }
        });

        return $oper;
    }

    private function pipeline(): OperFilterPipeline
    {
        $filterHost = new class {
            use HasDynamicFilter;

            public function apply($query, array $params, string $condition, $model, int $depth, ?OperFilterPipeline $pipeline)
            {
                return $this->applyFilters($query, $params, $condition, $model, $depth, $pipeline);
            }
        };

        return new OperFilterPipeline(
            new RelationResolver(),
            fn ($query, array $params, string $condition, $model, int $depth = 1, ?OperFilterPipeline $pipeline = null) => $filterHost->apply($query, $params, $condition, $model, $depth, $pipeline),
            fn (): int => $this->depth,
            fn (int $depth): int => $this->depth = $depth,
            fn (int $count): int => $this->conditionCount += $count,
            fn (): int => $this->conditionCount
        );
    }
}
