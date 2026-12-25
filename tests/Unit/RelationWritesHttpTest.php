<?php

namespace Ronu\RestGenericClass\Tests\Unit;

use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Orchestra\Testbench\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Ronu\RestGenericClass\Core\Controllers\RestController;
use Ronu\RestGenericClass\Core\Middleware\InjectRequestParams;
use Ronu\RestGenericClass\Core\Middleware\TransformData;
use Ronu\RestGenericClass\Core\Models\BaseModel;
use Ronu\RestGenericClass\Core\Providers\RestGenericClassServiceProvider;
use Ronu\RestGenericClass\Core\Requests\BaseFormRequest;
use Ronu\RestGenericClass\Core\Services\BaseService;
use Ronu\RestGenericClass\Core\Traits\ManagesRelations;

/**
 * v3.2.1: the writes over HTTP, through the routes and middlewares a project uses. The coordinator tests
 * inject their own closures, so nobody noticed that the trait had lost four methods and answered 500.
 */
final class RelationWritesHttpTest extends TestCase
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
        $app['config']->set('database.connections.other', $sqlite);
        $app['config']->set('logging.channels.rest-generic-class', ['driver' => 'monolog', 'handler' => \Monolog\Handler\NullHandler::class]);
    }

    protected function setUp(): void
    {
        parent::setUp();
        Schema::create('write_users', function ($t) {
            $t->increments('id');
            $t->string('name')->nullable();
            $t->integer('level')->nullable();
        });
        // Everything a user is related to lives on another connection.
        Schema::connection('other')->create('write_devices', function ($t) {
            $t->increments('id');
            $t->unsignedInteger('user_id');
            $t->string('platform');
        });
        Schema::connection('other')->create('write_skills', function ($t) {
            $t->increments('id');
            $t->string('name');
        });
        Schema::connection('other')->create('write_user_skills', function ($t) {
            $t->unsignedInteger('user_id');
            $t->unsignedInteger('skill_id');
            $t->integer('level')->nullable();
            $t->unique(['user_id', 'skill_id']);
        });
        DB::table('write_users')->insert([['id' => 1, 'name' => 'Ana'], ['id' => 2, 'name' => 'Luis']]);
        DB::connection('other')->table('write_devices')->insert([['id' => 1, 'user_id' => 1, 'platform' => 'ios'], ['id' => 2, 'user_id' => 2, 'platform' => 'web']]);
        DB::connection('other')->table('write_skills')->insert([['id' => 1, 'name' => 'PHP'], ['id' => 2, 'name' => 'SQL'], ['id' => 3, 'name' => 'Vue']]);
        DB::connection('other')->table('write_user_skills')->insert(['user_id' => 1, 'skill_id' => 1, 'level' => 5]);

        $inject = fn (string $pairs) => InjectRequestParams::class . ':' . $pairs;
        $c = WriteUserController::class;
        $device = fn (string $scenario) => $inject("_relation=devices,_scenario={$scenario}");
        $skill = fn (string $scenario) => $inject("_relation=skills,_scenario={$scenario}");

        Route::post('users', [$c, 'store']);
        Route::put('users/{id}', [$c, 'update'])->whereNumber('id');
        Route::post('users/validate', [$c, 'actionValidate']);
        Route::post('users/custom', [$c, 'custom']);

        Route::get('users/{parent_id}/devices', [$c, 'listRelation'])->middleware($inject('_relation=devices'));
        Route::post('users/{parent_id}/devices', [$c, 'createRelation'])->middleware($device('create_device'));
        Route::post('users/{parent_id}/devices/bulk', [$c, 'createRelation'])->middleware($device('bulk_create_device'));
        Route::put('users/{parent_id}/devices/bulk', [$c, 'updateRelation'])->middleware($device('bulk_update_device'));
        Route::delete('users/{parent_id}/devices/bulk', [$c, 'deleteRelation'])->middleware($device('bulk_delete_device'));
        Route::put('users/{parent_id}/devices/{relatedId}', [$c, 'updateRelation'])->middleware($device('update_device'));
        Route::delete('users/{parent_id}/devices/{relatedId}', [$c, 'deleteRelation'])->middleware($device('delete'));

        foreach (['attach', 'bulk_attach', 'sync', 'toggle'] as $scenario) {
            Route::post("users/{parent_id}/skills/{$scenario}", [$c, 'attachRelation'])->middleware($skill($scenario));
        }
        Route::delete('users/{parent_id}/skills/bulk', [$c, 'detachRelation'])->middleware($skill('bulk_detach'));
        Route::delete('users/{parent_id}/skills/{relatedId}', [$c, 'detachRelation'])->middleware($skill('detach'));
        Route::put('users/{parent_id}/skills/bulk', [$c, 'updatePivotRelation'])->middleware($skill('bulk_update_pivot'));
        Route::put('users/{parent_id}/skills/{relatedId}', [$c, 'updatePivotRelation'])->middleware($skill('update_pivot'));
        // The mode is left to the client, as a hand-written route may do.
        Route::post('users/{parent_id}/skills', [$c, 'attachRelation'])->middleware($inject('_relation=skills'));
    }

    private function devices(): array
    {
        return DB::connection('other')->table('write_devices')->orderBy('id')->get()->map(fn ($r) => "{$r->id}:{$r->user_id}:{$r->platform}")->all();
    }

    private function skills(): array
    {
        return DB::connection('other')->table('write_user_skills')->orderBy('user_id')->orderBy('skill_id')->get()
            ->map(fn ($r) => "{$r->user_id}:{$r->skill_id}:{$r->level}")->all();
    }

    // -------------------------------------------------------------------------
    // One to many
    // -------------------------------------------------------------------------

    public function testCreate(): void
    {
        $this->postJson('users/1/devices', ['platform' => 'android'])
            ->assertCreated()->assertJsonPath('success', true)->assertJsonPath('model.platform', 'android')->assertJsonMissingPath('model.parent_id');
        $this->postJson('users/1/devices/bulk', ['devices' => [['platform' => 'a'], ['platform' => 'b']]])->assertCreated()->assertJsonCount(2, 'models');

        $this->assertSame(['1:1:ios', '2:2:web', '3:1:android', '4:1:a', '5:1:b'], $this->devices());
    }

    public function testUpdateAndDeleteOnlyReachTheRowsOfTheParent(): void
    {
        $this->putJson('users/1/devices/1', ['platform' => 'mac'])->assertOk()->assertJsonPath('model.platform', 'mac');
        $this->putJson('users/1/devices/2', ['platform' => 'mac'])->assertNotFound();
        $this->putJson('users/1/devices/bulk', ['devices' => [['id' => 1, 'platform' => 'x'], ['id' => 2, 'platform' => 'x']]])
            ->assertOk()->assertJsonPath('success', false)->assertJsonPath('error.not_found_ids', [2]);
        $this->assertSame(['1:1:x', '2:2:web'], $this->devices());

        $this->deleteJson('users/1/devices/2')->assertNotFound();
        $this->deleteJson('users/1/devices/1')->assertOk();
        $this->deleteJson('users/2/devices/bulk', ['devices' => [2]])->assertOk()->assertJsonPath('success', true);
        $this->assertSame([], $this->devices());
    }

    // -------------------------------------------------------------------------
    // Many to many: the route parameters are not pivot columns
    // -------------------------------------------------------------------------

    public function testAttach(): void
    {
        $this->postJson('users/2/skills/attach', ['skill_id' => 2, 'level' => 3])->assertOk()->assertJson(['attached' => [2]]);
        $this->postJson('users/2/skills/bulk_attach', ['skills' => [['skill_id' => 1, 'level' => 1], ['skill_id' => 3, 'level' => 2]]])->assertOk();

        $this->assertSame(['1:1:5', '2:1:1', '2:2:3', '2:3:2'], $this->skills());
    }

    public function testSyncAndToggle(): void
    {
        $this->postJson('users/1/skills/sync', ['skills' => [['skill_id' => 2, 'level' => 7]]])->assertOk()->assertJson(['attached' => [2], 'updated' => []]);
        $this->assertSame(['1:2:7'], $this->skills());

        $this->postJson('users/1/skills/toggle', [2, 3])->assertOk()->assertJson(['attached' => [3]]);
        $this->assertSame(['1:3:'], $this->skills());
    }

    public function testUpdatePivotAndDetach(): void
    {
        $this->putJson('users/1/skills/1', ['level' => 9])->assertOk()->assertJsonPath('pivot.level', 9);
        $this->putJson('users/1/skills/bulk', ['skills' => [['skill_id' => 1, 'level' => 8]]])->assertOk();
        $this->assertSame(['1:1:8'], $this->skills());

        $this->deleteJson('users/1/skills/1')->assertOk()->assertJson(['detached' => 1]);
        $this->postJson('users/1/skills/sync', [1, 2, 3])->assertOk();
        $this->deleteJson('users/1/skills/bulk', ['skills' => [1, 3]])->assertOk()->assertJson(['detached' => 2]);
        $this->assertSame(['1:2:'], $this->skills());
    }

    /** v3.3.0: the ids, not their positions, and each row with its own columns. */
    public function testABulkAttachAnswersTheIds(): void
    {
        $this->postJson('users/2/skills/bulk_attach', ['skills' => [3, ['skill_id' => 1, 'level' => 4], 2]])
            ->assertOk()->assertExactJson(['attached' => [3, 1, 2]]);
        $this->assertSame(['1:1:5', '2:1:4', '2:2:', '2:3:'], $this->skills());

        $this->postJson('users/2/skills/sync', [2])->assertOk()->assertExactJson(['attached' => [], 'detached' => [1, 3], 'updated' => []]);
        $this->postJson('users/2/skills/bulk_attach', ['skills' => [['level' => 1]]])->assertStatus(400);
    }

    public function testABulkPivotUpdateAnswersEveryRecord(): void
    {
        $this->postJson('users/1/skills/attach', ['skill_id' => 2])->assertOk();

        $answer = $this->putJson('users/1/skills/bulk', ['skills' => [['skill_id' => 1, 'level' => 8], ['skill_id' => 2, 'level' => 9]]])->assertOk();
        $this->assertSame([[1, 8], [2, 9]], array_map(fn ($r) => [$r['id'], $r['pivot']['level']], $answer->json()));
    }

    public function testOnlyTheDeclaredPivotColumnsAreUpdated(): void
    {
        $this->putJson('users/1/skills/1', ['level' => 9, 'user_id' => 2])->assertOk();
        $this->putJson('users/1/skills/1', ['nope' => 1])->assertOk()->assertJsonPath('pivot.level', 9);
        $this->putJson('users/1/skills/1', [])->assertOk();

        $this->assertSame(['1:1:9'], $this->skills());
    }

    public function testAScalarWhereTheDataShouldBeIsA400(): void
    {
        $this->postJson('users/1/skills/sync', ['skills' => 'all'])->assertStatus(400);
        $this->assertSame(['1:1:5'], $this->skills());
    }

    /** The transaction was opened on the default connection, so nothing here was rolled back. */
    public function testAFailureLeavesNothingBehindOnTheConnectionItWritesTo(): void
    {
        $this->postJson('users/1/devices/bulk', ['devices' => [['platform' => 'kept?'], ['platform' => null]]])->assertStatus(500);

        $this->assertSame(['1:1:ios', '2:2:web'], $this->devices());
        $this->assertSame(0, DB::connection('other')->transactionLevel());
        $this->assertSame(0, DB::connection('main')->transactionLevel());
    }

    /** What the suite missed: a method the trait calls and nobody defines. */
    public function testEveryMethodTheTraitCallsExists(): void
    {
        preg_match_all('/\$this->(\w+)\(/', file_get_contents((new \ReflectionClass(ManagesRelations::class))->getFileName()), $calls);

        $this->assertNotEmpty($calls[1]);
        foreach (array_unique($calls[1]) as $method) {
            $this->assertTrue(method_exists(WriteUserController::class, $method), $method);
        }
    }

    // -------------------------------------------------------------------------
    // _relation, _scenario and _specific from the client
    // -------------------------------------------------------------------------

    public static function overrides(): array
    {
        return ['query' => ['?_relation=skills&_scenario=sync', []], 'body' => ['', ['_relation' => 'skills', '_scenario' => 'none']]];
    }

    #[DataProvider('overrides')]
    public function testTheRouteDecidesRelationAndScenario(string $query, array $body): void
    {
        $this->postJson("users/1/devices{$query}", $body)->assertStatus(422)->assertJsonValidationErrors('platform');
        $this->postJson("users/1/devices{$query}", $body + ['platform' => 'tv'])->assertCreated();
        $this->assertSame(['1:1:5'], $this->skills());

        $list = $this->getJson('users/1/devices' . ($query ?: '?_relation=skills'))->assertOk();
        $this->assertSame(['ios', 'tv'], array_column($list->json('data'), 'platform'));
    }

    public static function refusedScenarios(): array
    {
        return [['none'], ['sync'], ['detach'], ['update'], ['delete'], ['nope'], ['create_device'], [['none']]];
    }

    #[DataProvider('refusedScenarios')]
    public function testTheClientCannotTurnTheValidationOff(mixed $scenario): void
    {
        foreach (['users', 'users/custom'] as $uri) {
            $this->postJson($uri, ['_scenario' => $scenario, 'level' => 'x'])->assertStatus(400);
        }
        $this->assertSame(2, DB::table('write_users')->count());
    }

    public function testTheClientCannotSkipTheRulesOfTheKeysItLeavesOut(): void
    {
        $this->postJson('users', ['_specific' => true, 'level' => 1])->assertStatus(422)->assertJsonValidationErrors('name');
        config(['rest-generic-class.validation.allow_specific' => true]);
        $this->postJson('users', ['_specific' => true, 'level' => 1])->assertOk();
    }

    public function testTheScenariosOfTheActionAreStillAccepted(): void
    {
        $this->postJson('users', ['_scenario' => 'create', 'name' => 'Eva'])->assertOk();
        $this->postJson('users', ['_scenario' => 'bulk_create', 'writeuser' => [['name' => 'A'], ['name' => 'B']]])->assertOk();
        $this->putJson('users/1', ['_scenario' => 'update', 'name' => 'Ana María'])->assertOk();
        $this->postJson('users/2/skills?_scenario=sync', [2, 3])->assertOk();
        $this->postJson('users/2/skills?_scenario=none', [1])->assertStatus(400);

        $this->assertSame(['Ana María', 'Luis', 'Eva', 'A', 'B'], DB::table('write_users')->orderBy('id')->pluck('name')->all());
        $this->assertSame(['1:1:5', '2:2:', '2:3:'], $this->skills());
    }

    public function testAProjectMayDeclareMore(): void
    {
        config(['rest-generic-class.validation.client_scenarios' => ['create_device']]);
        $this->postJson('users/custom', ['_scenario' => 'create_device', 'platform' => 'x'])->assertOk();
    }

    /** The generated forms validate one field at a time this way; the endpoint writes nothing. */
    public function testTheValidateEndpointKeepsBoth(): void
    {
        $this->postJson('users/validate', ['_scenario' => 'create', '_specific' => true, 'level' => 1])->assertOk();
        $this->postJson('users/validate', ['_scenario' => 'create', '_specific' => true, 'level' => 'x'])->assertStatus(422);
        $this->postJson('users/validate', ['_scenario' => 'create_device'])->assertStatus(422)->assertJsonValidationErrors('platform');
        $this->postJson('users/validate', ['_scenario' => 'nope'])->assertStatus(400);
    }
}

class WriteUser extends BaseModel
{
    const MODEL = 'WriteUser';
    const RELATIONS = ['devices', 'skills'];
    protected $connection = 'main';
    protected $table = 'write_users';
    protected $fillable = ['name', 'level'];
    public $timestamps = false;

    public function devices(): HasMany
    {
        return $this->hasMany(WriteDevice::class, 'user_id');
    }

    public function skills(): BelongsToMany
    {
        return $this->belongsToMany(WriteSkill::class, 'write_user_skills', 'user_id', 'skill_id')->withPivot('level');
    }
}

class WriteDevice extends BaseModel
{
    const MODEL = 'WriteDevice';
    const RELATIONS = [];
    protected $connection = 'other';
    protected $table = 'write_devices';
    protected $fillable = ['user_id', 'platform'];
    public $timestamps = false;
}

class WriteSkill extends BaseModel
{
    const MODEL = 'WriteSkill';
    const RELATIONS = [];
    protected $connection = 'other';
    protected $table = 'write_skills';
    protected $fillable = ['name'];
    public $timestamps = false;
}

class WriteUserRequest extends BaseFormRequest
{
    public function rules(): array
    {
        return $this->parseRules($this->pathRules());
    }

    public function pathRules(): string
    {
        return __DIR__ . '/Fixtures/write_rules.php';
    }
}

class WriteUserController extends RestController
{
    use ManagesRelations;

    protected array $oneToManyConfig = ['devices' => [
        'relationship' => 'devices',
        'relatedModel' => WriteDevice::class,
        'parentModel' => WriteUser::class,
        'mutation' => ['dataKey' => ['devices']],
    ]];
    protected array $manyToManyConfig = ['skills' => [
        'relationship' => 'skills',
        'relatedModel' => WriteSkill::class,
        'parentModel' => WriteUser::class,
        'relatedKey' => 'skill_id',
        'mutation' => ['dataKey' => ['skills'], 'pivotColumns' => ['level']],
    ]];

    public function __construct()
    {
        $this->modelClass = new WriteUser();
        $this->service = new BaseService(WriteUser::class);
        $this->middleware(TransformData::class . ':' . WriteUserRequest::class);
    }

    public function custom(): array
    {
        return ['ok' => true];
    }
}
