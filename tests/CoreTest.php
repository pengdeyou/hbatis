<?php

declare(strict_types=1);

namespace Hbatis\Tests;

use Hbatis\Sql\CaseExpression;
use Hbatis\Sql\ColumnRef;
use Hbatis\Sql\FunctionCall;
use PHPUnit\Framework\TestCase;

use function Hbatis\delete;
use function Hbatis\insert;
use function Hbatis\select;
use function Hbatis\update;

/** 核心层测试：SQL 表达式语言与 Schema。 */
class CoreTest extends Fixtures
{
    protected function setUp(): void
    {
        $this->setUpDatabase();
    }

    protected function tearDown(): void
    {
        $this->tearDownDatabase();
    }

    public function testInsertReturnsGeneratedKey(): void
    {
        $result = $this->engine->execute(
            insert($this->users)->values(['name' => '张三', 'email' => 'a@example.com'])
        );
        $this->assertSame(1, (int) $result->lastInsertId());

        $rows = $this->engine->execute(select($this->users))->all();
        $this->assertCount(1, $rows);
        $this->assertSame('张三', $rows[0]['name']);
    }

    public function testSelectWithWhereAndOrder(): void
    {
        $this->seedUsers();
        $connection = $this->engine->connect();
        $result = $connection->execute(
            select($this->users)
                ->where($this->users->c->age->gt(26))
                ->order_by($this->users->c->age->desc())
        );
        $names = array_column($result->all(), 'name');
        $this->assertSame(['王五', '张三'], $names);
        $connection->close();
    }

    public function testSelectSupportsAndOrComposition(): void
    {
        $this->seedUsers();
        $connection = $this->engine->connect();
        $result = $connection->execute(
            select($this->users)->where(
                \Hbatis\Sql\ClauseList::of($this->users->c->age->ge(25))
                    ->and($this->users->c->age->eq(40))
            )
        );
        $this->assertCount(1, $result->all());

        $result = $connection->execute(
            select($this->users)->where(
                \Hbatis\Sql\ClauseList::of($this->users->c->name->eq('张三'))
                    ->or($this->users->c->name->eq('李四'))
            )
        );
        $this->assertCount(2, $result->all());
        $connection->close();
    }

    public function testInAndBetweenAndNull(): void
    {
        $this->seedUsers();
        $connection = $this->engine->connect();
        $result = $connection->execute(
            select($this->users)->where($this->users->c->name->in(['张三', '李四']))
        );
        $this->assertCount(2, $result->all());

        $result = $connection->execute(
            select($this->users)->where($this->users->c->age->between(25, 30))
        );
        $this->assertCount(2, $result->all());

        $result = $connection->execute(
            select($this->users)->where($this->users->c->email->is_null())
        );
        $this->assertCount(1, $result->all());
        $connection->close();
    }

    public function testLikeAndContains(): void
    {
        $this->seedUsers();
        $connection = $this->engine->connect();
        $result = $connection->execute(
            select($this->users)->where($this->users->c->email->contains('example'))
        );
        $this->assertCount(3, $result->all());

        $result = $connection->execute(
            select($this->users)->where($this->users->c->name->starts_with('张'))
        );
        $this->assertCount(1, $result->all());
        $connection->close();
    }

    public function testUpdateAndDelete(): void
    {
        $this->seedUsers();
        $this->engine->execute(
            update($this->users)->where($this->users->c->name->eq('张三'))->values(['name' => '张三丰'])
        );
        $rows = $this->engine->execute(select($this->users)->where($this->users->c->name->eq('张三丰')))->all();
        $this->assertCount(1, $rows);

        $affected = $this->engine->execute(
            delete($this->users)->where($this->users->c->name->eq('张三丰'))
        )->rowCount();
        $this->assertSame(1, $affected);
        $this->assertCount(3, $this->engine->execute(select($this->users))->all());
    }

    public function testUpdateWithoutWhereIsRejected(): void
    {
        $this->expectException(\Hbatis\Orm\Exception\HbatisException::class);
        $this->engine->execute(update($this->users)->values(['name' => 'x']));
    }

    public function testDeleteWithoutWhereIsRejected(): void
    {
        $this->expectException(\Hbatis\Orm\Exception\HbatisException::class);
        $this->engine->execute(delete($this->users));
    }

    public function testLimitOffsetAndDistinct(): void
    {
        $this->seedUsers();
        $connection = $this->engine->connect();
        $result = $connection->execute(select($this->users)->order_by($this->users->c->id->asc())->limit(2)->offset(1));
        $this->assertCount(2, $result->all());
        $this->assertSame('李四', $result->all()[0]['name']);
        $connection->close();
    }

    public function testAggregateGroupByHaving(): void
    {
        $this->seedUsers();
        $connection = $this->engine->connect();
        $select = select(
            new ColumnRef(null, 'active'),
            (new FunctionCall('COUNT', [new ColumnRef($this->users, 'id')]))->label('cnt')
        )->select_from($this->users)->group_by(new ColumnRef(null, 'active'));
        $result = $connection->execute($select);
        $this->assertCount(1, $result->all());
        $this->assertSame(4, (int) $result->all()[0]['cnt']);
        $connection->close();
    }

    public function testHavingWithAggregateFunction(): void
    {
        $this->seedUsers();
        $connection = $this->engine->connect();
        $select = select(
            new ColumnRef(null, 'active'),
            (new FunctionCall('COUNT', [new ColumnRef(null, '*')]))->label('cnt')
        )->select_from($this->users)
            ->group_by(new ColumnRef(null, 'active'))
            ->having($this->users->c->id->count()->gt(2));
        $result = $connection->execute($select);
        $this->assertCount(1, $result->all());
        $this->assertSame(4, (int) $result->all()[0]['cnt']);
        $connection->close();
    }

    public function testJoinAndOuterJoin(): void
    {
        $this->seedUsers();
        $this->engine->begin(function ($connection): void {
            $connection->execute(insert($this->addresses)->values(['user_id' => 1, 'city' => '深圳']));
            $connection->execute(insert($this->addresses)->values(['user_id' => 2, 'city' => '广州']));
        });
        $connection = $this->engine->connect();
        $result = $connection->execute(
            select($this->users->c->name, $this->addresses->c->city)
                ->select_from($this->users)
                ->join($this->addresses, $this->addresses->c->user_id->eq($this->users->c->id))
        );
        $this->assertCount(2, $result->all());

        $result = $connection->execute(
            select($this->users->c->name, $this->addresses->c->city)
                ->select_from($this->users)
                ->outerjoin($this->addresses, $this->addresses->c->user_id->eq($this->users->c->id))
        );
        $this->assertCount(4, $result->all());
        $connection->close();
    }

    public function testSubqueryAndUnion(): void
    {
        $this->seedUsers();
        $connection = $this->engine->connect();
        $sub = select($this->users->c->id)->select_from($this->users)
            ->where($this->users->c->age->gt(35));
        $result = $connection->execute(
            select($this->users)->where($this->users->c->id->in($sub))
        );
        $this->assertCount(1, $result->all());

        $union = select($this->users->c->name)->select_from($this->users)
            ->union(select($this->users->c->email)->select_from($this->users));
        $result = $connection->execute($union);
        $this->assertCount(8, $result->all());
        $connection->close();
    }

    public function testCte(): void
    {
        $this->seedUsers();
        $connection = $this->engine->connect();
        $cte = select(
            $this->users->c->active->label('active'),
            (new FunctionCall('COUNT', [new ColumnRef(null, '*')]))->label('cnt')
        )->select_from($this->users)->group_by($this->users->c->active);
        $result = $connection->execute(
            select(new ColumnRef(null, 'cnt'))->select_from((new \Hbatis\Schema\Table('t')))
                ->cte('t', $cte)
        );
        $this->assertCount(1, $result->all());
        $connection->close();
    }

    public function testCaseExpression(): void
    {
        $this->seedUsers();
        $connection = $this->engine->connect();
        $case = CaseExpression::of()
            ->when($this->users->c->age->lt(30), \Hbatis\Sql\Literal::of("'年轻'"))
            ->otherwise(\Hbatis\Sql\Literal::of("'成熟'"))
            ->label('level');
        $result = $connection->execute(select($case)->select_from($this->users));
        $levels = array_column($result->all(), 'level');
        $this->assertContains('年轻', $levels);
        $this->assertContains('成熟', $levels);
        $connection->close();
    }

    public function testBatchInsert(): void
    {
        $rows = [];
        for ($i = 1; $i <= 50; $i++) {
            $rows[] = ['name' => '批量' . $i, 'age' => $i];
        }
        $this->engine->execute(insert($this->users)->values($rows));
        $this->assertCount(50, $this->engine->execute(select($this->users))->all());
    }

    public function testUpsertOnConflict(): void
    {
        $this->seedUsers();
        $statement = insert($this->users)->values(['id' => 1, 'name' => '冲突', 'email' => 'x@x.com']);
        $statement->on_conflict_do_update(['id'], ['name', 'email']);
        $this->engine->execute($statement);
        $rows = $this->engine->execute(select($this->users)->where($this->users->c->id->eq(1)))->all();
        $this->assertCount(1, $rows);
        $this->assertSame('冲突', $rows[0]['name']);
    }

    public function testTransactionRollback(): void
    {
        try {
            $this->engine->begin(function (): void {
                $this->engine->execute(insert($this->users)->values(['name' => '回滚']));
                throw new \RuntimeException('boom');
            });
            $this->fail('应抛出异常');
        } catch (\RuntimeException $e) {
            $this->assertSame('boom', $e->getMessage());
        }
        $this->assertCount(0, $this->engine->execute(select($this->users))->all());
    }

    public function testMetadataReflectAndDrop(): void
    {
        $this->assertTrue($this->metadata->find('users') !== null);
        $reflected = $this->metadata->reflect($this->engine, 'users');
        $this->assertSame('users', $reflected->getName());
        $this->assertContains('name', $reflected->getColumnNames());

        $this->metadata->drop_all($this->engine);
        $this->expectException(\Hbatis\Orm\Exception\HbatisException::class);
        $this->metadata->reflect($this->engine, 'users');
    }
}
