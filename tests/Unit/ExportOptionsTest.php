<?php

namespace Ronu\RestGenericClass\Tests\Unit;

use Illuminate\Http\Request;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Ronu\RestGenericClass\Core\Services\BaseService;
use Ronu\RestGenericClass\Core\Services\Support\ExportOptions;
use Ronu\RestGenericClass\Core\Services\Support\RelationQueryFilter;
use Ronu\RestGenericClass\Core\Services\Support\RelationReadCoordinator;
use Ronu\RestGenericClass\Tests\Unit\Fixtures\BootsContractDatabase;
use Ronu\RestGenericClass\Tests\Unit\Fixtures\ContractUser;
use Symfony\Component\HttpKernel\Exception\HttpException;

/** v3.2.1: the client no longer picks any Blade view, nor any file name. */
final class ExportOptionsTest extends TestCase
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

    public static function names(): array
    {
        return [
            ['informe 2026.xlsx', 'informe 2026.xlsx'],
            ['café.xlsx', 'café.xlsx'],
            ['skills.csv', 'skills.csv'],
            ['SKILLS.XLSX', 'SKILLS.xlsx'],
            ['skills', 'skills.xlsx'],
            ['../../etc/x', 'x.xlsx'],
            ['a/b.xlsx', 'b.xlsx'],
            ['a\\b.xlsx', 'b.xlsx'],
            ['page.html', 'page.html.xlsx'],
            ["a\r\nSet-Cookie: x\"%.xlsx", 'a_Set-Cookie_ x_.xlsx'],
            ['', 'export.xlsx'],
            ['..', 'export.xlsx'],
            ['.xlsx', 'xlsx.xlsx'],
            [['x'], 'export.xlsx'],
            [null, 'export.xlsx'],
            ["\xff\xfe.xlsx", 'export.xlsx'],
        ];
    }

    #[DataProvider('names')]
    public function testTheFileName(mixed $sent, string $expected): void
    {
        $this->assertSame($expected, ExportOptions::filename($sent, 'export.xlsx', ExportOptions::SPREADSHEETS));
    }

    public function testALongNameIsCut(): void
    {
        $this->assertSame(str_repeat('ñ', 150) . '.pdf', ExportOptions::filename(str_repeat('ñ', 400) . '.pdf', 'x.pdf', ['pdf']));
    }

    /** Refused before the data is read, so before the optional PDF package is needed. */
    public function testAnUndeclaredViewIsA400(): void
    {
        $relation = new RelationReadCoordinator(fn () => [], fn () => null, new RelationQueryFilter(), fn () => [], fn () => 15);
        $calls = [
            fn () => (new BaseService(ContractUser::class))->exportPdf(['template' => 'emails.reset']),
            fn () => $relation->exportPdf(Request::create('/x', 'GET', ['template' => 'emails.reset'])),
            fn () => ExportOptions::template(['pdf']),
        ];
        foreach ($calls as $call) {
            try {
                $call();
                $this->fail('accepted');
            } catch (HttpException $e) {
                $this->assertSame(400, $e->getStatusCode());
            }
        }
    }

    public function testDeclaredViews(): void
    {
        $this->assertSame('pdf', ExportOptions::template(null));
        config(['rest-generic-class.export.templates' => ['pdf', 'reports.users']]);
        $this->assertSame('reports.users', ExportOptions::template('reports.users'));
    }
}
