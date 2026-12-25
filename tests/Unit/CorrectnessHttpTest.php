<?php

namespace Ronu\RestGenericClass\Tests\Unit;

use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\QueryException;
use Illuminate\Pagination\CursorPaginator;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Orchestra\Testbench\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Ronu\RestGenericClass\Core\Controllers\RestController;
use Ronu\RestGenericClass\Core\Exports\ModelExport;
use Ronu\RestGenericClass\Core\Helpers\DatabaseErrorParserException;
use Ronu\RestGenericClass\Core\Middleware\InjectRequestParams;
use Ronu\RestGenericClass\Core\Models\BaseModel;
use Ronu\RestGenericClass\Core\Providers\RestGenericClassServiceProvider;
use Ronu\RestGenericClass\Core\Services\BaseService;
use Ronu\RestGenericClass\Core\Traits\ManagesRelations;
use Ronu\RestGenericClass\Core\Traits\ValidatesExistenceInDatabase;

/** v3.3.0: composite keys, transactions, filters and page sizes of the lists, errors, exports and `exists` rules. */
final class CorrectnessHttpTest extends TestCase
{
    protected function getPackageProviders($app): array
    {
        return [RestGenericClassServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $sqlite = ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''];
        $app['config']->set('database.default', 'main');
        $app['config']->set('database.connections.main', $sqlite);
        $app['config']->set('database.connections.shop', $sqlite);
        $app['config']->set('cache.default', 'array');
        $app['config']->set('rest-generic-class.validation.connection', 'shop');
        $app['config']->set('logging.channels.rest-generic-class', ['driver' => 'monolog', 'handler' => \Monolog\Handler\NullHandler::class]);
        if (str_contains($this->name(), 'WithTheCacheOn')) {
            $app['config']->set('rest-generic-class.validation.cache_enabled', true);
        }
    }

    protected function setUp(): void
    {
        parent::setUp();
        Schema::connection('shop')->create('fix_products', function ($t) {
            $t->increments('id');
            $t->string('name');
        });
        Schema::connection('shop')->create('fix_prices', function ($t) {
            $t->unsignedInteger('product_id');
            $t->string('currency');
            $t->integer('amount');
            $t->primary(['product_id', 'currency']);
        });
        $this->table('fix_products')->insert(array_map(fn ($i) => ['id' => $i, 'name' => "P{$i}"], range(1, 20)));
        $this->table('fix_prices')->insert([
            ['product_id' => 1, 'currency' => 'EUR', 'amount' => 10],
            ['product_id' => 1, 'currency' => 'USD', 'amount' => 11],
            ['product_id' => 2, 'currency' => 'EUR', 'amount' => 20],
        ]);

        $p = FixPriceController::class;
        Route::get('prices/{id}', [$p, 'show']);
        Route::put('prices/{id}', [$p, 'update']);
        Route::delete('prices/by-id', [$p, 'deleteById']);
        Route::delete('prices/{id}', [$p, 'destroy']);
        Route::post('prices/bulk', [$p, 'updateMultiple']);
        $c = FixProductController::class;
        Route::get('products', [$c, 'index']);
        Route::post('products', [$c, 'store']);
        Route::post('products/bulk', [$c, 'updateMultiple']);
        $prices = InjectRequestParams::class . ':_relation=prices';
        Route::get('products/{parent_id}/prices', [$c, 'listRelation'])->middleware($prices);
        Route::get('products/{parent_id}/prices/{relatedId}', [$c, 'showRelation'])->middleware($prices);
        Route::put('products/{parent_id}/prices/{relatedId}', [$c, 'updateRelation'])->middleware($prices);
        Route::delete('products/{parent_id}/prices/bulk', [$c, 'deleteRelation'])->middleware("{$prices},_scenario=bulk_delete");
        Route::delete('products/{parent_id}/prices/{relatedId}', [$c, 'deleteRelation'])->middleware($prices);
    }

    /** The paginators keep, in static properties, resolvers that read the application of this test. */
    protected function tearDown(): void
    {
        parent::tearDown();
        Paginator::currentPageResolver(static fn (): int => 1);
        Paginator::currentPathResolver(static fn (): string => '/');
        Paginator::queryStringResolver(static fn (): array => []);
        CursorPaginator::currentCursorResolver(static fn () => null);
    }

    private function table(string $name): \Illuminate\Database\Query\Builder
    {
        return DB::connection('shop')->table($name);
    }

    private function prices(): array
    {
        return $this->table('fix_prices')->orderBy('product_id')->orderBy('currency')->get()
            ->map(fn ($r) => "{$r->product_id}:{$r->currency}:{$r->amount}")->all();
    }

    // ------------------------------------------------------------------ composite keys

    public function testARecordIsAddressedByItsWholeKey(): void
    {
        $this->getJson('prices/1,USD')->assertOk()->assertJsonPath('amount', 11);
        $this->getJson('prices/' . rawurlencode('{"currency":"EUR","product_id":2}'))->assertOk()->assertJsonPath('amount', 20);
        $this->getJson('prices/1,GBP')->assertNotFound();

        $this->putJson('prices/1,USD', ['amount' => 99])->assertOk()->assertJsonPath('model.amount', 99);
        $this->assertSame(['1:EUR:10', '1:USD:99', '2:EUR:20'], $this->prices());

        $this->postJson('prices/bulk', ['fixprice' => [['product_id' => 1, 'currency' => 'EUR', 'amount' => 5]]])->assertOk();
        $this->deleteJson('prices/1,USD')->assertOk();
        $this->assertSame(['1:EUR:5', '2:EUR:20'], $this->prices());

        $this->deleteJson('prices/by-id', ['ids' => ['2,EUR', ['product_id' => 1, 'currency' => 'EUR']]])->assertOk()->assertJsonPath('success', true);
        $this->assertSame([], $this->prices());
    }

    public function testPartOfAKeyIsA400AndWritesNothing(): void
    {
        $this->getJson('prices/1')->assertStatus(400);
        $this->putJson('prices/1', ['amount' => 0])->assertStatus(400);
        $this->deleteJson('prices/1')->assertStatus(400);
        $this->deleteJson('prices/1,')->assertStatus(400);
        $this->deleteJson('prices/by-id', ['ids' => ['2,EUR', 1]])->assertStatus(400);
        $this->postJson('prices/bulk', ['fixprice' => [['product_id' => 1, 'amount' => 0]]])->assertStatus(400);
        $this->getJson('products/1/prices/1')->assertStatus(400);
        $this->putJson('products/1/prices/1', ['amount' => 0])->assertStatus(400);
        $this->deleteJson('products/1/prices/1')->assertStatus(400);
        $this->deleteJson('products/1/prices/bulk', [1])->assertStatus(400);

        $this->assertSame(['1:EUR:10', '1:USD:11', '2:EUR:20'], $this->prices());
    }

    public function testChildrenWithACompositeKey(): void
    {
        $this->getJson('products/1/prices/1,USD')->assertOk()->assertJsonPath('amount', 11);
        $this->getJson('products/1/prices/2,EUR')->assertNotFound();
        $this->putJson('products/1/prices/1,USD', ['amount' => 7])->assertOk()->assertJsonPath('model.amount', 7);
        $this->deleteJson('products/1/prices/1,EUR')->assertOk();

        $this->assertSame(['1:USD:7', '2:EUR:20'], $this->prices());
    }

    public function testTheOldMeaningCanBeKept(): void
    {
        config(['rest-generic-class.strict_composite_keys' => false]);
        $this->getJson('prices/2')->assertOk()->assertJsonPath('amount', 20);
    }

    public function testAnIncompleteModelIsNotSaved(): void
    {
        $price = FixPrice::query()->select('product_id')->first();

        $this->expectException(\LogicException::class);
        $price->delete();
    }

    // ------------------------------------------------------------------ transactions

    public function testAWriteThatAnswersNoIsRolledBackAndClosed(): void
    {
        FixProductService::$fail = true;
        try {
            $this->postJson('products', ['name' => 'left behind'])->assertOk()->assertJsonPath('success', false);
        } finally {
            FixProductService::$fail = false;
        }

        $this->assertSame(20, $this->table('fix_products')->count());
        $this->assertSame(0, DB::connection('shop')->transactionLevel());
        $this->assertSame(0, DB::connection('main')->transactionLevel());
    }

    /** The transaction was opened on the default connection. */
    public function testAnErrorHalfwayLeavesNothing(): void
    {
        $this->postJson('products/bulk', ['fixproduct' => [['id' => 1, 'name' => 'changed'], ['name' => 'no id']]])->assertStatus(400);

        $this->assertSame('P1', $this->table('fix_products')->where('id', 1)->value('name'));
        $this->assertSame(0, DB::connection('shop')->transactionLevel());
    }

    // ------------------------------------------------------------------ filters of a relation endpoint

    public static function filters(): array
    {
        return [
            'as always' => ['{"and":["amount >= 11"]}', ['USD']],
            'pipes' => ['{"and":["amount|>=|11"]}', ['USD']],
            'pipes, between' => ['{"or":["amount|between|1,10"]}', ['EUR']],
            'pipes, null' => ['{"and":["currency|not null"]}', ['EUR', 'USD']],
            'pipes, not in' => ['{"and":["currency|notin|USD,GBP"]}', ['EUR']],
            'a list' => ['["currency|=|EUR"]', ['EUR']],
        ];
    }

    #[DataProvider('filters')]
    public function testAFilterOfARelation(string $oper, array $expected): void
    {
        $answer = $this->getJson('products/1/prices?oper=' . urlencode($oper))->assertOk();
        $this->assertSame($expected, array_column($answer->json('data'), 'currency'));
    }

    public static function brokenFilters(): array
    {
        return [['["amount"]'], ['["amount ~ 3"]'], ['["amount|date|3"]'], ['["amount between 3"]'], ['["amount|between|1,2,3"]'],
            ['{"xor":["amount = 1"]}'], ['{"and":"amount = 1"}'], ['{"and":[["amount","=",1]]}']];
    }

    /** They answered the whole relation, as if nothing had been asked for. */
    #[DataProvider('brokenFilters')]
    public function testAFilterThatIsNotUnderstoodIsA400(string $oper): void
    {
        $this->getJson('products/1/prices?oper=' . urlencode($oper))->assertStatus(400);
    }

    public function testTheOldFilterBehaviourCanBeKept(): void
    {
        config(['rest-generic-class.filtering.reject_invalid_relation_filters' => false]);
        $this->getJson('products/1/prices?oper=' . urlencode('["amount ~ 3"]'))->assertOk()->assertJsonCount(2, 'data');
    }

    // ------------------------------------------------------------------ page sizes

    public static function sizes(): array
    {
        return [[-5, 15], [0, 15], ['x', 15], [3, 3], ['4', 4]];
    }

    #[DataProvider('sizes')]
    public function testThePageSize(mixed $size, int $rows): void
    {
        foreach ([false, true] as $infinity) {
            $page = urlencode(json_encode(['pageSize' => $size, 'infinity' => $infinity]));
            $this->getJson("products?pagination={$page}")->assertOk()->assertJsonCount($rows, 'data');
            $this->getJson("products/1/prices?pagination={$page}")->assertOk()->assertJsonCount(2, 'data');
        }
    }

    public function testThePageSizeHasALimitIfTheProjectSetsOne(): void
    {
        config(['rest-generic-class.filtering.max_page_size' => 5]);
        foreach (['{"pageSize":1000}', '{"pageSize":1000,"infinity":true}', '{"page":1}'] as $page) {
            $this->getJson('products?pagination=' . urlencode($page))->assertOk()->assertJsonCount(5, 'data');
        }
    }

    // ------------------------------------------------------------------ errors of a list

    public function testADatabaseErrorOfAListReachesTheApplicationAsItIs(): void
    {
        $this->withoutExceptionHandling();
        Schema::connection('shop')->drop('fix_products');
        config(['rest-generic-class.filtering.strict_column_validation' => false]);

        try {
            $this->getJson('products');
            $this->fail('no error');
        } catch (QueryException) {
            $this->addToAssertionCount(1);
        }

        config(['rest-generic-class.errors.expose_driver_detail' => true]);
        $this->expectException(DatabaseErrorParserException::class);
        $this->getJson('products');
    }

    // ------------------------------------------------------------------ exports

    public function testAnExportNeverCarriesAFormula(): void
    {
        // The Excel package is optional: without it, its interfaces are enough for this.
        foreach (['FromArray', 'WithHeadings', 'WithStrictNullComparison'] as $concern) {
            if (!interface_exists("Maatwebsite\\Excel\\Concerns\\{$concern}")) {
                eval("namespace Maatwebsite\\Excel\\Concerns; interface {$concern} {}");
            }
        }

        $rows = [['a' => '=1+1', 'b' => '-12.5', 'c' => -3, 'd' => 0, 'e' => null], ['a' => '@x', 'b' => '+34 600', 'c' => '-cmd', 'd' => 'x=1', 'e' => "\t=1"]];
        $export = new ModelExport($rows, ['a', 'b', 'c', 'd', 'e', '=evil()']);

        $this->assertSame([["'=1+1", '-12.5', -3, 0, null, null], ["'@x", "'+34 600", "'-cmd", 'x=1', "'\t=1", null]], $export->array());
        $this->assertSame("'=evil()", $export->headings()[5]);

        config(['rest-generic-class.export.escape_formulas' => false]);
        $this->assertSame('=1+1', $export->array()[0][0]);
    }

    // ------------------------------------------------------------------ `exists` rules

    public function testEveryIdMustExist(): void
    {
        $rules = new FixRules();

        $this->assertTrue($rules->validateIdsExistInTable([1, '2'], 'fix_products')['success']);
        $answer = $rules->validateIdsExistInTable([1, 998, 'abc', '3x'], 'fix_products');
        $this->assertFalse($answer['success']);
        $this->assertSame([998, 'abc', '3x'], $answer['missing_ids']);
        $this->assertSame([1], $answer['existing_ids']);
    }

    /** `pluck` read the whole table. */
    public function testOnlyTheIdsOfTheRuleAreRead(): void
    {
        $sql = [];
        DB::connection('shop')->listen(function ($query) use (&$sql) {
            $sql[] = $query->sql;
        });
        (new FixRules())->validateIdsExistInTable([1, 2], 'fix_products');
        (new FixRules())->validateIdsExistNotDeleted([1, 2], 'fix_products', deletedAtColumn: null);

        $reads = array_values(array_filter($sql, fn ($query) => str_contains($query, 'from "fix_products"')));
        $this->assertCount(2, $reads);
        foreach ($reads as $query) {
            $this->assertStringContainsString(' in (', $query);
        }
    }

    public function testARecordJustWrittenIsSeenWithTheCacheOn(): void
    {
        $exists = fn (int $id) => (new FixRules())->validateIdsExistInTable([$id], 'public.fix_products')['success'];
        DB::connection('shop')->statement("ATTACH DATABASE ':memory:' AS public");
        DB::connection('shop')->statement('CREATE TABLE public.fix_products (id integer primary key, name text)');

        $this->assertFalse($exists(30));
        DB::connection('shop')->statement("INSERT INTO public.fix_products VALUES (30, 'x')");
        $this->assertFalse($exists(30), 'cached');

        DB::connection('shop')->transaction(function () use ($exists) {
            FixProduct::query()->create(['name' => 'any write to the table']);
            $this->assertFalse($exists(30), 'not before the commit');
        });
        $this->assertTrue($exists(30));
    }
}

class FixProduct extends BaseModel
{
    const MODEL = 'FixProduct';
    const RELATIONS = ['prices'];
    protected $connection = 'shop';
    protected $table = 'fix_products';
    protected $fillable = ['name'];
    public $timestamps = false;

    public function prices(): HasMany
    {
        return $this->hasMany(FixPrice::class, 'product_id');
    }
}

/** As the generator writes it: the key is the first column. */
class FixPrice extends BaseModel
{
    const MODEL = 'FixPrice';
    const RELATIONS = [];
    protected $connection = 'shop';
    protected $table = 'fix_prices';
    protected $primaryKey = 'product_id';
    public $incrementing = false;
    protected $fillable = ['product_id', 'currency', 'amount'];
    public $timestamps = false;
}

class FixProductService extends BaseService
{
    public static bool $fail = false;

    public function __construct()
    {
        parent::__construct(FixProduct::class);
    }

    public function create(array $params): array
    {
        return self::$fail ? ['success' => false] + parent::create($params) : parent::create($params);
    }
}

class FixPriceService extends BaseService
{
    public function __construct()
    {
        parent::__construct(FixPrice::class);
    }
}

class FixProductController extends RestController
{
    use ManagesRelations;

    protected array $oneToManyConfig = ['prices' => [
        'relationship' => 'prices',
        'relatedModel' => FixPrice::class,
        'parentModel' => FixProduct::class,
        'mutation' => ['dataKey' => ['prices']],
    ]];

    public function __construct()
    {
        $this->modelClass = new FixProduct();
        $this->service = new FixProductService();
    }
}

class FixPriceController extends RestController
{
    public function __construct()
    {
        $this->modelClass = new FixPrice();
        $this->service = new FixPriceService();
    }
}

class FixRules
{
    use ValidatesExistenceInDatabase;

    public function __construct()
    {
        $this->initializeValidatesExistenceInDatabase();
    }
}
