<?php

declare(strict_types=1);

namespace Hbatis\Tests;

use Hbatis\Engine;
use Hbatis\Orm\Exception\HbatisException;
use Hbatis\Schema\Column;
use Hbatis\Schema\Index;
use Hbatis\Schema\MetaData;
use Hbatis\Schema\Table;
use Hbatis\Types\IntegerType;
use Hbatis\Types\StringType;
use PHPUnit\Framework\TestCase;

/**
 * DDL 幂等测试：建表 / 建索引可以反复执行。
 */
class DdlTest extends TestCase
{
    private ?Engine $engine = null;

    protected function setUp(): void
    {
        $this->engine = new Engine('sqlite:///:memory:');
    }

    protected function tearDown(): void
    {
        $this->engine?->dispose();
        $this->engine = null;
    }

    private function schema(): MetaData
    {
        $schema = new MetaData();
        $table = new Table(
            'ddl_items',
            $schema,
            Column::make('id', new IntegerType(), ['primary_key' => true, 'autoincrement' => true]),
            Column::make('name', new StringType(50)),
        );
        $table->add_index(Index::of('idx_ddl_items_name', ['name']));
        $schema->add_table($table);
        return $schema;
    }

    public function testCreateAllIsIdempotent(): void
    {
        $schema = $this->schema();
        $schema->create_all($this->engine);
        // 第二次不应报错
        $schema->create_all($this->engine);
        $this->assertTrue($schema->table_exists($this->engine, 'ddl_items'));
    }

    public function testCreateAllStillCreatesNewTables(): void
    {
        $schema = $this->schema();
        $schema->create_all($this->engine);

        // 再加一张新表，重复执行应把新表建上
        $schema->add_table(new Table(
            'ddl_more',
            $schema,
            Column::make('id', new IntegerType(), ['primary_key' => true, 'autoincrement' => true]),
        ));
        $schema->create_all($this->engine);

        $this->assertTrue($schema->table_exists($this->engine, 'ddl_more'));
        $this->assertTrue($schema->table_exists($this->engine, 'ddl_items'));
    }

    public function testCreateAllSkipsExistingIndexes(): void
    {
        $schema = $this->schema();
        $schema->create_all($this->engine);
        $this->assertTrue($schema->index_exists($this->engine, 'idx_ddl_items_name'));

        // 重复建索引会报错，这里应被跳过
        $schema->create_all($this->engine);
        $this->assertTrue($schema->index_exists($this->engine, 'idx_ddl_items_name'));
    }

    public function testForceCreateAllThrowsOnExistingTable(): void
    {
        $schema = $this->schema();
        $schema->create_all($this->engine);

        $this->expectException(HbatisException::class);
        $schema->create_all($this->engine, true);
    }

    public function testTableAndIndexExistenceReportsFalseForMissing(): void
    {
        $schema = $this->schema();
        $this->assertFalse($schema->table_exists($this->engine, 'not_there'));
        $this->assertFalse($schema->index_exists($this->engine, 'not_there_idx'));
    }

    public function testDropAllIsIdempotent(): void
    {
        $schema = $this->schema();
        $schema->create_all($this->engine);
        $schema->drop_all($this->engine);
        // 重复删除不应报错
        $schema->drop_all($this->engine);
        $this->assertFalse($schema->table_exists($this->engine, 'ddl_items'));
    }
}
