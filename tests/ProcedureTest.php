<?php

declare(strict_types=1);

namespace Hbatis\Tests;

use Hbatis\Dialect\MySqlDialect;
use Hbatis\Dialect\MssqlDialect;
use Hbatis\Dialect\OracleDialect;
use Hbatis\Dialect\PostgreSqlDialect;
use Hbatis\Dialect\SqliteDialect;
use Hbatis\Engine;
use Hbatis\Orm\Exception\HbatisException;
use Hbatis\Sql\Compiler\SqlCompiler;
use Hbatis\Sql\ProcedureCall;
use Hbatis\Sql\ProcedureParam;
use Hbatis\Types\IntegerType;
use Hbatis\Types\TextType;
use PHPUnit\Framework\TestCase;

/**
 * 存储过程 / 函数调用测试。
 *
 * <p>SQLite 通过注册 PHP UDF 验证真实调用链路；各方言 SQL 渲染直接断言编译结果。</p>
 */
class ProcedureTest extends TestCase
{
    private ?Engine $engine = null;

    protected function tearDown(): void
    {
        $this->engine?->dispose();
        $this->engine = null;
    }

    private function compile(ProcedureCall $call, object $dialect): \Hbatis\Sql\CompiledStatement
    {
        return (new SqlCompiler($dialect))->compile($call);
    }

    public function testMySqlProcedureRendering(): void
    {
        $compiled = $this->compile(
            new ProcedureCall('sp_add', [1, 'a']),
            new MySqlDialect()
        );
        $this->assertSame('CALL `sp_add`(?, ?)', $compiled->sql);
        $this->assertCount(2, $compiled->params);
    }

    public function testPostgreSqlProcedureCastsParameters(): void
    {
        $compiled = $this->compile(
            new ProcedureCall('sp_add', [1, 'a']),
            new PostgreSqlDialect()
        );
        $this->assertSame('CALL "sp_add"(CAST(? AS INTEGER), CAST(? AS TEXT))', $compiled->sql);
    }

    public function testOracleProcedureUsesPlSqlBlock(): void
    {
        $compiled = $this->compile(
            new ProcedureCall('sp_add', [1]),
            new OracleDialect()
        );
        $this->assertSame('BEGIN "sp_add"(CAST(? AS NUMBER)); END;', $compiled->sql);
    }

    public function testSqlServerProcedureUsesExec(): void
    {
        $compiled = $this->compile(
            new ProcedureCall('sp_add', [1, 'a']),
            new MssqlDialect()
        );
        $this->assertSame('EXEC [sp_add] ?, ?', $compiled->sql);
    }

    public function testFunctionAndTableFunctionRendering(): void
    {
        $function = $this->compile(
            new ProcedureCall('fn_calc', [1], ProcedureCall::FUNCTION),
            new MySqlDialect()
        );
        $this->assertSame('SELECT `fn_calc`(?)', $function->sql);

        $table = $this->compile(
            new ProcedureCall('fn_list', [1], ProcedureCall::TABLE_FUNCTION),
            new MySqlDialect()
        );
        $this->assertSame('SELECT * FROM `fn_list`(?)', $table->sql);

        $oracle = $this->compile(
            new ProcedureCall('fn_list', [1], ProcedureCall::TABLE_FUNCTION),
            new OracleDialect()
        );
        $this->assertSame('SELECT * FROM TABLE("fn_list"(CAST(? AS NUMBER)))', $oracle->sql);
    }

    public function testExplicitParameterTypeIsUsedForCast(): void
    {
        $compiled = $this->compile(
            new ProcedureCall('sp_add', [
                new ProcedureParam(5, new IntegerType()),
                new ProcedureParam('x', new TextType()),
            ]),
            new PostgreSqlDialect()
        );
        $this->assertSame('CALL "sp_add"(CAST(? AS INTEGER), CAST(? AS TEXT))', $compiled->sql);
    }

    public function testNullParameterIsNotCast(): void
    {
        $compiled = $this->compile(
            new ProcedureCall('sp_add', [null]),
            new PostgreSqlDialect()
        );
        $this->assertSame('CALL "sp_add"(?)', $compiled->sql);
    }

    public function testUnknownModeIsRejected(): void
    {
        $this->expectException(HbatisException::class);
        $this->expectExceptionMessage('未知的存储过程调用形态');
        $this->compile(new ProcedureCall('sp', [], 'unknown'), new MySqlDialect());
    }

    public function testCallScalarFunctionOnSqlite(): void
    {
        $this->engine = new Engine('sqlite:///:memory:');
        $connection = $this->engine->connect();
        $connection->pdo()->sqliteCreateFunction('hbatis_double', static fn ($x) => (float) $x * 2, 1);
        $connection->close();

        $value = $this->engine->callFunction('hbatis_double', [21]);
        $this->assertEquals(42, (float) $value);
    }

    public function testCallFunctionWithExplicitType(): void
    {
        $this->engine = new Engine('sqlite:///:memory:');
        $connection = $this->engine->connect();
        $connection->pdo()->sqliteCreateFunction(
            'hbatis_concat',
            static fn ($a, $b) => $a . '|' . $b,
            2
        );
        $connection->close();

        $value = $this->engine->callFunction('hbatis_concat', [
            new ProcedureParam('甲', new TextType()),
            new ProcedureParam('乙', new TextType()),
        ]);
        $this->assertSame('甲|乙', (string) $value);
    }

    public function testProcedureCallIsRejectedOnSqlite(): void
    {
        $dialect = new SqliteDialect();
        $this->assertFalse($dialect->supportsProcedureCall());
    }

    public function testCallThroughSessionUsesSessionConnection(): void
    {
        $this->engine = new Engine('sqlite:///:memory:');
        $connection = $this->engine->connect();
        $connection->pdo()->sqliteCreateFunction('hbatis_triple', static fn ($x) => (float) $x * 3, 1);
        $connection->close();

        // 用 SessionFactory 打开会话
        $factory = \Hbatis\Orm\SessionFactory::builder()->engine($this->engine)->build();
        $ormSession = $factory->open_session();
        $value = $ormSession->callFunction('hbatis_triple', [14]);
        $this->assertEquals(42, (float) $value);
        $ormSession->close();
    }
    public function testProcedureCallTriggersSqlEvents(): void
    {
        $this->engine = new Engine('sqlite:///:memory:');
        $connection = $this->engine->connect();
        $connection->pdo()->sqliteCreateFunction('hbatis_double', static fn ($x) => (float) $x * 2, 1);
        $connection->close();

        $sqls = [];
        $this->engine->on(
            \Hbatis\Event\Event::BEFORE_CURSOR_EXECUTE,
            function ($conn, $statement) use (&$sqls): void {
                $sqls[] = $statement->sql;
            }
        );
        $this->engine->callFunction('hbatis_double', [1]);
        $this->assertCount(1, $sqls);
        $this->assertStringContainsString('hbatis_double', $sqls[0]);
    }
}
