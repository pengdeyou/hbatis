<?php

declare(strict_types=1);

namespace Hbatis\Tests;

use Hbatis\Orm\Exception\HbatisException;

use function Hbatis\select;

/**
 * 表的列快捷访问与 FROM 推断。
 *
 * <p>覆盖 {@code $table->col} 快捷方式、{@code select($table)} 自动 FROM、
 * {@code select_from} 去重（避免 FROM a, a 自连接）、列推断 FROM。</p>
 */
class TableShortcutTest extends Fixtures
{
    protected function setUp(): void
    {
        $this->setUpDatabase();
    }

    protected function tearDown(): void
    {
        $this->tearDownDatabase();
    }

    private function compile($stmt): string
    {
        return $this->engine->getCompiler()->compile($stmt)->sql;
    }

    public function testColumnShortcutEqualsColumnCollection(): void
    {
        $short = $this->users->name;
        $long = $this->users->c->name;

        $this->assertInstanceOf(\Hbatis\Sql\ColumnRef::class, $short);
        $this->assertSame($long->getName(), $short->getName());
        $this->assertSame($long->getTable(), $short->getTable());
        $this->assertSame(
            $this->engine->getCompiler()->compile(select($this->users)->where($this->users->c->name->eq('张三')))->sql,
            $this->engine->getCompiler()->compile(select($this->users)->where($this->users->name->eq('张三')))->sql
        );
    }

    public function testTableNameAliasAndMetadataAccessors(): void
    {
        $this->assertSame('users', $this->users->getName());
        $this->assertNull($this->users->getAlias());
        $this->assertSame($this->metadata, $this->users->getMetadata());

        $aliased = $this->users->alias('u');
        $this->assertSame('u', $aliased->getAlias());
        $this->assertSame('u', $aliased->getRef());
        $this->assertSame('users', $this->users->getName(), 'alias() 返回副本，原表不变');
    }

    public function testUnknownColumnThrowsClearError(): void
    {
        $this->expectException(HbatisException::class);
        $this->expectExceptionMessageMatches('/没有列 "no_such_column"/');
        $this->users->no_such_column;
    }

    public function testIssetReportsColumnExistence(): void
    {
        $this->assertTrue(isset($this->users->name));
        $this->assertFalse(isset($this->users->no_such_column));
        $this->assertTrue(isset($this->users->c));
    }

    public function testSelectTableAutoFillsFrom(): void
    {
        $sql = $this->compile(select($this->users));
        $this->assertStringContainsString('FROM "users"', $sql);
        $this->assertSame(1, substr_count($sql, 'FROM'));
    }

    public function testSelectFromSameSourceIsDeduplicated(): void
    {
        // 旧写法会产生 FROM "users", "users"（自连接）
        $sql = $this->compile(select($this->users)->select_from($this->users));
        $this->assertSame(1, substr_count($sql, 'FROM'));
        $this->assertStringContainsString('FROM "users"', $sql);
    }

    public function testSelectColumnInfersFrom(): void
    {
        $sql = $this->compile(select($this->users->name));
        $this->assertStringContainsString('FROM "users"', $sql);
    }

    public function testSelectAcrossTablesDoesNotInferFrom(): void
    {
        // 跨表无法推断，仍需显式 select_from
        $sql = $this->compile(select($this->users->name, $this->addresses->city));
        $this->assertStringNotContainsString('FROM', $sql);
    }

    public function testShortcutSyntaxExecutesEndToEnd(): void
    {
        $this->seedUsers();
        $rows = $this->engine->execute(
            select($this->users)->where($this->users->active->eq(true))->order_by($this->users->age->desc())
        )->all();

        $this->assertCount(4, $rows);
        $this->assertSame('王五', $rows[0]['name']);
    }

    public function testJoinWithShortcutColumns(): void
    {
        $sql = $this->compile(
            select($this->users->name, $this->addresses->city)
                ->select_from($this->users)
                ->join($this->addresses, $this->addresses->user_id->eq($this->users->id))
        );
        $this->assertStringContainsString('INNER JOIN "addresses"', $sql);
        $this->assertStringContainsString('ON "addresses"."user_id" = "users"."id"', $sql);
    }
}
