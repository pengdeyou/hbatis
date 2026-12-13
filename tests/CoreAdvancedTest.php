<?php

declare(strict_types=1);

namespace Hbatis\Tests;

use Hbatis\Engine;
use Hbatis\Schema\Column;
use Hbatis\Schema\MetaData;
use Hbatis\Schema\Table;
use Hbatis\Sql\Select;
use Hbatis\Sql\Update;
use Hbatis\Sql\Window;
use Hbatis\Types\IntegerType;
use Hbatis\Types\NumericType;
use Hbatis\Types\StringType;
use PHPUnit\Framework\TestCase;

/**
 * Core 层高级能力测试：窗口函数、PIVOT / UNPIVOT、递归 CTE、批量 CASE WHEN 更新。
 */
class CoreAdvancedTest extends TestCase
{
    private Engine $engine;
    private MetaData $metadata;
    private Table $sales;
    private Table $wide;
    private Table $employees;

    protected function setUp(): void
    {
        $this->engine = new Engine('sqlite:///:memory:');
        $this->metadata = new MetaData();

        $this->sales = new Table(
            'adv_sales',
            $this->metadata,
            Column::make('id', new IntegerType(), ['primary_key' => true, 'autoincrement' => true]),
            Column::make('dept', new StringType(20)),
            Column::make('year', new IntegerType()),
            Column::make('amount', new NumericType(10, 2)),
        );

        $this->wide = new Table(
            'adv_wide',
            $this->metadata,
            Column::make('id', new IntegerType(), ['primary_key' => true, 'autoincrement' => true]),
            Column::make('label', new StringType(20)),
            Column::make('q1', new NumericType(10, 2)),
            Column::make('q2', new NumericType(10, 2)),
        );

        $this->employees = new Table(
            'adv_employees',
            $this->metadata,
            Column::make('id', new IntegerType(), ['primary_key' => true, 'autoincrement' => true]),
            Column::make('name', new StringType(20)),
            Column::make('parent_id', new IntegerType()),
        );

        $this->metadata->create_all($this->engine);
        $this->seed();
    }

    protected function tearDown(): void
    {
        $this->engine->dispose();
    }

    private function seed(): void
    {
        $this->engine->begin(function ($connection): void {
            $connection->execute((new \Hbatis\Sql\Insert($this->sales))->values([
                ['dept' => 'A', 'year' => 2024, 'amount' => '100.00'],
                ['dept' => 'A', 'year' => 2025, 'amount' => '200.00'],
                ['dept' => 'B', 'year' => 2024, 'amount' => '50.00'],
                ['dept' => 'B', 'year' => 2025, 'amount' => '300.00'],
            ]));
            $connection->execute((new \Hbatis\Sql\Insert($this->wide))->values([
                ['label' => 'x', 'q1' => '1.50', 'q2' => '2.50'],
                ['label' => 'y', 'q1' => '3.50', 'q2' => '4.50'],
            ]));
            $connection->execute((new \Hbatis\Sql\Insert($this->employees))->values([
                ['name' => '老板', 'parent_id' => null],
                ['name' => '经理', 'parent_id' => 1],
                ['name' => '组长', 'parent_id' => 2],
                ['name' => '员工', 'parent_id' => 3],
            ]));
        });
    }

    public function testWindowFunctionRanksWithinPartition(): void
    {
        $select = (new Select())
            ->select(
                $this->sales->c->dept,
                $this->sales->c->amount,
                $this->sales->c->amount->rank()->over(
                    Window::of()->partition_by($this->sales->c->dept)->order_by($this->sales->c->amount->desc())
                )->label('rk')
            )
            ->select_from($this->sales)
            ->order_by($this->sales->c->dept, $this->sales->c->amount->desc());

        $rows = $this->engine->execute($select)->all();
        $this->assertCount(4, $rows);
        $this->assertSame('A', $rows[0]['dept']);
        $this->assertSame(1, (int) $rows[0]['rk']);
        $this->assertSame(2, (int) $rows[1]['rk']);
        $this->assertSame('B', $rows[2]['dept']);
        $this->assertSame(1, (int) $rows[2]['rk']);
        $this->assertSame(2, (int) $rows[3]['rk']);
    }

    public function testWindowFunctionRunningTotal(): void
    {
        $window = Window::of()
            ->partition_by($this->sales->c->dept)
            ->order_by($this->sales->c->amount)
            ->frame('ROWS BETWEEN UNBOUNDED PRECEDING AND CURRENT ROW');

        $select = (new Select())
            ->select(
                $this->sales->c->dept,
                $this->sales->c->amount,
                $this->sales->c->amount->sum()->over($window)->label('running')
            )
            ->select_from($this->sales)
            ->order_by($this->sales->c->dept, $this->sales->c->amount);

        $rows = $this->engine->execute($select)->all();
        // A 组：100 → 100+200 = 300（窗口内按金额升序累计）
        $this->assertSame(100.0, (float) $rows[0]['running']);
        $this->assertSame(300.0, (float) $rows[1]['running']);
        // B 组：50 → 50+300 = 350
        $this->assertSame(50.0, (float) $rows[2]['running']);
        $this->assertSame(350.0, (float) $rows[3]['running']);
    }

    public function testRowNumberWindow(): void
    {
        $select = (new Select())
            ->select(
                $this->sales->c->dept,
                $this->sales->c->amount->row_number()->over(
                    Window::of()->partition_by($this->sales->c->dept)->order_by($this->sales->c->amount)
                )->label('rn')
            )
            ->select_from($this->sales)
            ->order_by($this->sales->c->dept, $this->sales->c->amount);

        $rows = $this->engine->execute($select)->all();
        $this->assertSame(1, (int) $rows[0]['rn']);
        $this->assertSame(2, (int) $rows[1]['rn']);
        $this->assertSame(1, (int) $rows[2]['rn']);
        $this->assertSame(2, (int) $rows[3]['rn']);
    }

    public function testPivotAggregatesCategories(): void
    {
        $select = (new Select())
            ->select($this->sales->c->dept)
            ->select_from($this->sales)
            ->group_by($this->sales->c->dept)
            ->pivot($this->sales->c->amount, [2024, 2025], 'SUM', $this->sales->c->year)
            ->order_by($this->sales->c->dept);

        $rows = $this->engine->execute($select)->all();
        $this->assertCount(2, $rows);
        $this->assertSame('A', $rows[0]['dept']);
        $this->assertSame(100.0, (float) $rows[0]['2024']);
        $this->assertSame(200.0, (float) $rows[0]['2025']);
        $this->assertSame(50.0, (float) $rows[1]['2024']);
        $this->assertSame(300.0, (float) $rows[1]['2025']);
    }

    public function testUnpivotExpandsColumnsToRows(): void
    {
        $select = (new Select())
            ->select($this->wide->c->id, $this->wide->c->label)
            ->select_from($this->wide)
            ->unpivot(
                [$this->wide->c->id, $this->wide->c->label],
                [$this->wide->c->q1, $this->wide->c->q2],
                'metric',
                'val'
            )
            ->order_by($this->wide->c->id);

        $rows = $this->engine->execute($select)->all();
        $this->assertCount(4, $rows);
        $this->assertSame('q1', $rows[0]['metric']);
        $this->assertSame(1.5, (float) $rows[0]['val']);
        $this->assertSame('q2', $rows[1]['metric']);
        $this->assertSame(2.5, (float) $rows[1]['val']);
        $this->assertSame('x', $rows[0]['label']);
    }

    public function testRecursiveCteBuildsHierarchy(): void
    {
        $tree = new Table('adv_emp_tree');
        $tree->append_column(Column::make('id', new IntegerType()));
        $tree->append_column(Column::make('name', new StringType(20)));
        $tree->append_column(Column::make('parent_id', new IntegerType()));
        $tree->append_column(Column::make('depth', new IntegerType()));

        $anchor = (new Select())
            ->select(
                $this->employees->c->id,
                $this->employees->c->name,
                $this->employees->c->parent_id,
                (new \Hbatis\Sql\Literal('0'))->label('depth')
            )
            ->select_from($this->employees)
            ->where($this->employees->c->parent_id->is_null());

        $recursive = (new Select())
            ->select(
                $this->employees->c->id,
                $this->employees->c->name,
                $this->employees->c->parent_id,
                $tree->c->depth->plus(1)
            )
            ->select_from($this->employees)
            ->join($tree, $this->employees->c->parent_id->eq($tree->c->id));

        $select = (new Select())
            ->select_from($tree)
            ->cte_recursive('adv_emp_tree', $anchor->union_all($recursive));

        $sql = $this->engine->getCompiler()->compile($select)->sql;
        $this->assertStringContainsString('WITH RECURSIVE', $sql);

        $rows = $this->engine->execute($select)->all();
        $this->assertCount(4, $rows);
        $depths = [];
        foreach ($rows as $row) {
            $depths[(int) $row['depth']][] = $row['name'];
        }
        $this->assertSame(['老板'], $depths[0]);
        $this->assertSame(['经理'], $depths[1]);
        $this->assertSame(['组长'], $depths[2]);
        $this->assertSame(['员工'], $depths[3]);
    }

    public function testBatchUpdateWithCaseWhen(): void
    {
        $update = (new Update($this->sales))
            ->set_case('dept', [
                [$this->sales->c->amount->gt(150), 'big'],
                [$this->sales->c->amount->gt(75), 'mid'],
            ], 'small')
            ->where($this->sales->c->year->eq(2024));

        $affected = $this->engine->execute($update)->rowCount();
        $this->assertSame(2, $affected);

        $rows = $this->engine->execute((new Select())->select_from($this->sales)
            ->where($this->sales->c->year->eq(2024)))->all();
        $byId = [];
        foreach ($rows as $row) {
            $byId[(int) $row['id']] = $row['dept'];
        }
        $this->assertSame('mid', $byId[1]);
        $this->assertSame('small', $byId[3]);
    }

    public function testUnionInsideSubqueryIsPreserved(): void
    {
        $inner = (new Select())
            ->select($this->sales->c->dept)
            ->select_from($this->sales)
            ->where($this->sales->c->year->eq(2024))
            ->union_all(
                (new Select())
                    ->select($this->sales->c->dept)
                    ->select_from($this->sales)
                    ->where($this->sales->c->year->eq(2025))
            );

        $sql = $this->engine->getCompiler()->compile((new Select())->select_from($inner))->sql;
        $this->assertStringContainsString('UNION ALL', $sql);

        $rows = $this->engine->execute((new Select())->select_from($inner))->all();
        $this->assertCount(4, $rows);
    }

    public function testUnionInsideCteBodyIsPreserved(): void
    {
        $cte = (new Select())
            ->select($this->sales->c->dept)
            ->select_from($this->sales)
            ->where($this->sales->c->year->eq(2024))
            ->union_all(
                (new Select())
                    ->select($this->sales->c->dept)
                    ->select_from($this->sales)
                    ->where($this->sales->c->year->eq(2025))
            );

        $sql = $this->engine->getCompiler()->compile(
            (new Select())->select_from(new Table('adv_cte_probe'))->cte('adv_cte', $cte)
        )->sql;
        $this->assertStringContainsString('UNION ALL', $sql);
    }

    public function testArithmeticOperators(): void
    {
        $select = (new Select())
            ->select($this->sales->c->amount->plus(10)->label('plus'))
            ->select_from($this->sales)
            ->where($this->sales->c->id->eq(1));

        $rows = $this->engine->execute($select)->all();
        $this->assertSame(110.0, (float) $rows[0]['plus']);
    }
}
