<?php

namespace Ronu\RestGenericClass\Tests\Unit;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Ronu\RestGenericClass\Core\Services\BaseService;
use Ronu\RestGenericClass\Core\Services\Support\RelationResolver;
use Ronu\RestGenericClass\Core\Traits\ManagesRelations;
use Ronu\RestGenericClass\Tests\Unit\Fixtures\BootsContractDatabase;
use Ronu\RestGenericClass\Tests\Unit\Fixtures\ContractDevice;
use Ronu\RestGenericClass\Tests\Unit\Fixtures\ContractUser;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * v3.2.1: every segment of `relations` must be a relation. Eloquent calls the method a segment names, and
 * what the model lacks goes to its query builder: `devices.truncate` used to empty the table.
 */
final class RelationPathTest extends TestCase
{
    use BootsContractDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootContractDatabase();
    }

    protected function tearDown(): void
    {
        $this->restoreContractDatabase();
        parent::tearDown();
    }

    private function service(): BaseService
    {
        return new BaseService(ContractUser::class);
    }

    private function controller(): object
    {
        return new class {
            use ManagesRelations;

            public $modelClass;
            protected array $oneToManyConfig = ['devices' => [
                'relationship' => 'devices',
                'relatedModel' => ContractDevice::class,
                'parentModel' => ContractUser::class,
            ]];

            public function __construct()
            {
                $this->modelClass = new ContractUser();
            }

            public function exportPayload(Request $request, mixed $parentId): array
            {
                return $this->relationReadCoordinator()->exportPayload($request, $parentId);
            }
        };
    }

    private function counts(): array
    {
        $connection = $this->db->getConnection();
        return [$connection->table('contract_users')->count(), $connection->table('contract_devices')->count()];
    }

    private function assertRefused(callable $call, string $what): void
    {
        $before = $this->counts();
        try {
            $call();
            $this->fail("{$what} was accepted");
        } catch (HttpException $e) {
            $this->assertSame(400, $e->getStatusCode(), "{$what}: {$e->getMessage()}");
        }
        $this->assertSame($before, $this->counts(), "{$what} changed the data");
    }

    public static function notRelations(): array
    {
        return [
            'builder method on the related model' => [['devices.truncate']],
            'builder method after a valid path' => [['father.devices.truncate']],
            'builder method with fields' => [['devices.truncate:id']],
            'spaces around the name' => [[' devices.truncate ']],
            'model method' => [['devices.delete']],
            'relation outside RELATIONS' => [['devices.user.posts']],
            'empty segment' => [['devices.']],
            'JSON string' => ['["devices.truncate"]'],
        ];
    }

    #[DataProvider('notRelations')]
    public function testTheMainEndpointsRefuseIt(mixed $relations): void
    {
        $this->assertRefused(fn () => $this->service()->list_all(['relations' => $relations]), 'list_all');
        $this->assertRefused(fn () => $this->service()->get_one(['relations' => $relations]), 'get_one');
        $this->assertRefused(fn () => $this->service()->show(['relations' => $relations], 3), 'show');
        $this->assertRefused(fn () => $this->service()->list_all(['relations' => $relations, 'hierarchy' => true]), 'hierarchy');
    }

    public static function notRelationsOfTheRelated(): array
    {
        return [
            'builder method' => [['truncate']],
            'builder method after a valid path' => [['user.truncate']],
            'the name as a key, a valid relation as its value' => [['truncate' => 'user']],
            'nested map' => [['user' => ['truncate']]],
            'JSON object' => ['{"truncate":"user"}'],
            'JSON scalar' => ['"truncate"'],
        ];
    }

    #[DataProvider('notRelationsOfTheRelated')]
    public function testTheRelationEndpointsRefuseIt(mixed $relations): void
    {
        $request = fn () => Request::create('/x', 'GET', ['_relation' => 'devices', 'relations' => $relations]);

        $this->assertRefused(fn () => $this->controller()->listRelation($request(), 3), 'listRelation');
        $this->assertRefused(fn () => $this->controller()->showRelation($request(), 3, 1), 'showRelation');
        $this->assertRefused(fn () => $this->controller()->exportPayload($request(), 3), 'export');
    }

    /** With the cache on, the versions of the related models were looked up before the whitelist check. */
    public function testTheCacheKeyDoesNotCallThemEither(): void
    {
        $container = \Illuminate\Container\Container::getInstance();
        $container['config']->set('cache', ['default' => 'array', 'stores' => ['array' => ['driver' => 'array']]]);
        $container['config']->set('rest-generic-class.cache', ['enabled' => true, 'store' => 'array', 'ttl' => 60, 'cacheable_methods' => ['list_all', 'get_one']]);
        $container->singleton('cache', fn ($app) => new \Illuminate\Cache\CacheManager($app));
        $container->instance('request', Request::create('/x'));
        Cache::clearResolvedInstances();

        foreach (['save', 'devices.save', 'devices.truncate'] as $path) {
            $this->assertRefused(fn () => $this->service()->list_all(['relations' => [$path]]), $path);
        }
    }

    public function testDeclaredPathsStillLoad(): void
    {
        $rows = $this->service()->list_all(['relations' => ['father.devices', 'devices:id,platform'], 'attr' => ['id' => 3]])['data'];

        $this->assertCount(1, $rows);
        $this->assertSame('ios', $rows[0]['devices'][0]['platform']);
        $this->assertSame([], $rows[0]['father']['devices']);

        $request = Request::create('/x', 'GET', ['_relation' => 'devices', 'relations' => ['user.father']]);
        $this->assertSame('Staff', $this->controller()->listRelation($request, 3)['data'][0]['user']['father']['name']);
    }

    public function testTheDepthIsLimited(): void
    {
        $path = fn (int $n) => implode('.', array_fill(0, $n, 'father'));

        $this->service()->list_all(['relations' => [$path(5)]]);
        $this->assertRefused(fn () => $this->service()->list_all(['relations' => [$path(6)]]), 'six levels');

        config(['rest-generic-class.filtering.max_relation_depth' => 6]);
        $this->service()->list_all(['relations' => [$path(6)]]);
    }

    /** A third-party model (Spatie's Role, ...) has no RELATIONS: only its typed relation methods count. */
    public function testARelatedModelWithoutRelationsOffersItsTypedRelationsOnly(): void
    {
        $resolver = new RelationResolver();
        $resolver->assertPath(PathOwner::class, 'vendor.owners');

        foreach (['vendor.truncate', 'vendor.untyped', 'vendor.withArgument', 'vendor.either', 'subject.owners', 'broken'] as $path) {
            $this->assertRefused(fn () => $resolver->assertPath(PathOwner::class, $path), $path);
        }
    }
}

class PathOwner extends \Illuminate\Database\Eloquent\Model
{
    const RELATIONS = ['vendor', 'subject', 'broken'];

    public function vendor(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(PathVendor::class);
    }

    public function subject(): \Illuminate\Database\Eloquent\Relations\MorphTo
    {
        return $this->morphTo();
    }

    /** Declared by mistake: not a relation. */
    public function broken(): string
    {
        return 'x';
    }
}

class PathVendor extends \Illuminate\Database\Eloquent\Model
{
    public function owners(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(PathOwner::class);
    }

    public function untyped()
    {
        return $this->hasMany(PathOwner::class);
    }

    public function withArgument(string $x): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(PathOwner::class, $x);
    }

    public function either(): string|int
    {
        return 1;
    }
}
