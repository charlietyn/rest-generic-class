<?php

namespace Ronu\RestGenericClass\Tests\Unit;

use Illuminate\Database\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Ronu\RestGenericClass\Core\Services\BaseService;
use Ronu\RestGenericClass\Core\Services\Support\ColumnGuard;
use Ronu\RestGenericClass\Core\Services\Support\RelationQueryFilter;
use Ronu\RestGenericClass\Core\Traits\HasDynamicFilter;
use Ronu\RestGenericClass\Tests\Unit\Fixtures\BootsContractDatabase;
use Ronu\RestGenericClass\Tests\Unit\Fixtures\ContractUser;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * v3.2.1: `ilike`, `not ilike` (relation endpoints) and `ilikeu` build raw SQL, and the text after `->` in
 * the field name reached it as it came.
 */
final class RawFieldTest extends TestCase
{
    use BootsContractDatabase;

    private const MARK = 'MARK(x)';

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

    public static function strictness(): array
    {
        return ['strict' => [true], 'not strict' => [false]];
    }

    #[DataProvider('strictness')]
    public function testTextThatIsNotAJsonPathIsA400(bool $strict): void
    {
        config(['rest-generic-class.filtering.strict_column_validation' => $strict]);
        $calls = [
            'ilikeu' => fn () => (new BaseService(ContractUser::class))->list_all(['oper' => ['and' => ['name->' . self::MARK . '|ilikeu|a']]]),
            'orderby' => fn () => (new BaseService(ContractUser::class))->list_all(['orderby' => [['name->' . self::MARK => 'asc']]]),
        ];
        foreach (['ilike', 'not ilike', 'like', '='] as $operator) {
            $calls["relation {$operator}"] = fn () => (new RelationQueryFilter())
                ->applySingleCondition(ContractUser::find(3)->devices(), 'platform->' . self::MARK . " {$operator} a", 'and');
        }

        foreach ($calls as $what => $call) {
            try {
                $call();
                $this->fail("{$what} was accepted");
            } catch (HttpException $e) {
                $this->assertSame(400, $e->getStatusCode(), $what);
            }
        }
    }

    public function testJsonPathsAreStillAccepted(): void
    {
        foreach (['name->city', 'name->a_b->c-d', 'name->tags[0]->x', 'contract_users.name->city'] as $column) {
            ColumnGuard::assertQueryable(new ContractUser(), $column, 'filter');
        }
        $this->addToAssertionCount(1);
    }

    /** The second barrier: whatever reaches the raw SQL is quoted by the grammar of the connection. */
    public function testTheFieldIsQuotedInRawSql(): void
    {
        $query = ContractUser::find(3)->devices();
        $filter = new RelationQueryFilter();
        $filter->applySingleCondition($query, 'platform ilike a', 'and');
        $filter->applySingleCondition($query, 'platform->city not ilike b', 'or');
        $this->assertStringContainsString('"platform" ILIKE ?', $query->toSql());
        $this->assertStringContainsString('json_extract("platform", \'$."city"\') NOT ILIKE ?', $query->toSql());

        $probe = new class {
            use HasDynamicFilter;

            public function sql(string $condition, string $logic): string
            {
                $query = ContractUser::query();
                $this->applyFilters($query, [$logic => [$condition]]);
                return $query->toSql();
            }
        };
        foreach (['and', 'or'] as $logic) {
            $this->assertStringContainsString(
                'unaccent(json_extract("contract_users"."name", \'$."city"\')) ILIKE unaccent(?)',
                $probe->sql('name->city|ilikeu|a', $logic)
            );
        }
    }
}
