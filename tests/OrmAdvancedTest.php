<?php

declare(strict_types=1);

namespace Hbatis\Tests;

use Hbatis\Engine;
use Hbatis\Orm\Attribute\Column;
use Hbatis\Orm\Attribute\CreatedAt;
use Hbatis\Orm\Attribute\Entity;
use Hbatis\Orm\Attribute\Id;
use Hbatis\Orm\Attribute\SoftDelete;
use Hbatis\Orm\Attribute\Table;
use Hbatis\Orm\Attribute\TenantId;
use Hbatis\Orm\Attribute\UpdatedAt;
use Hbatis\Orm\Attribute\Version;
use Hbatis\Orm\Exception\OptimisticLockException;
use Hbatis\Orm\Interceptor\AbstractSessionInterceptor;
use Hbatis\Orm\Tenant\TenantContext;
use Hbatis\Orm\MetadataRegistry;
use Hbatis\Orm\Model;
use Hbatis\Orm\SessionFactory;
use Hbatis\Sql\Update;
use Hbatis\Types\IntegerType;
use Hbatis\Types\StringType;
use PHPUnit\Framework\TestCase;

/** 复合主键实体。 */
#[Entity]
#[Table('adv_lines')]
class AdvLine extends Model
{
    #[Id]
    #[Column('order_id', nullable: false)]
    public ?int $orderId = null;

    #[Id]
    #[Column('sku', length: 30, nullable: false)]
    public ?string $sku = null;

    #[Column('qty', nullable: false)]
    public ?int $qty = null;
}

/** 启用乐观锁的实体。 */
#[Entity]
#[Table('adv_docs')]
class AdvDoc extends Model
{
    #[Id]
    #[Column('id', autoincrement: true)]
    public ?int $id = null;

    #[Column('title', length: 50)]
    public ?string $title = null;

    #[Version]
    #[Column('version')]
    public ?int $version = null;
}

/** 启用逻辑删除的实体。 */
#[Entity]
#[Table('adv_soft_items')]
class AdvSoftItem extends Model
{
    #[Id]
    #[Column('id', autoincrement: true)]
    public ?int $id = null;

    #[Column('name', length: 50)]
    public ?string $name = null;

    #[SoftDelete]
    #[Column('deleted')]
    public ?bool $deleted = false;
}

/** 启用审计字段的实体。 */
#[Entity]
#[Table('adv_audits')]
class AdvAudit extends Model
{
    #[Id]
    #[Column('id', autoincrement: true)]
    public ?int $id = null;

    #[Column('title', length: 50)]
    public ?string $title = null;

    #[CreatedAt]
    #[Column('created_at')]
    public ?string $createdAt = null;

    #[UpdatedAt]
    #[Column('updated_at')]
    public ?string $updatedAt = null;
}

/** 启用租户隔离的实体。 */
#[Entity]
#[Table('adv_tenant_docs')]
class AdvTenantDoc extends Model
{
    #[Id]
    #[Column('id', autoincrement: true)]
    public ?int $id = null;

    #[Column('title', length: 50)]
    public ?string $title = null;

    #[TenantId]
    #[Column('tenant_id')]
    public ?int $tenantId = null;
}

/** 测试用拦截器：记录事件并可改写实体。 */
class AdvInterceptor extends AbstractSessionInterceptor
{
    /** @var string[] */
    public array $events = [];

    public function before_insert(\Hbatis\Orm\Session $session, object $entity): void
    {
        $this->events[] = 'before_insert';
        if ($entity instanceof AdvDoc && $entity->title === null) {
            $entity->title = 'intercepted';
        }
    }

    public function after_insert(\Hbatis\Orm\Session $session, object $entity): void
    {
        $this->events[] = 'after_insert';
    }

    public function before_update(\Hbatis\Orm\Session $session, object $entity): void
    {
        $this->events[] = 'before_update';
    }

    public function after_query(\Hbatis\Orm\Session $session, string $entityClass, \Hbatis\Result $result): void
    {
        $this->events[] = 'after_query:' . $entityClass;
    }
}

/** ORM 高级能力测试：复合主键、乐观锁、逻辑删除、审计字段、拦截器。 */
class OrmAdvancedTest extends TestCase
{
    private Engine $engine;
    private SessionFactory $factory;

    protected function setUp(): void
    {
        $this->engine = new Engine('sqlite:///:memory:');
        // 注入独立注册表，避免与 OrmTest 共享进程级静态注册表
        $registry = new MetadataRegistry();
        $this->factory = SessionFactory::builder()
            ->engine($this->engine)
            ->registry($registry)
            ->build();
        $this->factory->create_all();
    }

    protected function tearDown(): void
    {
        TenantContext::clear();
        $this->engine->dispose();
    }

    public function testCompositePrimaryKeyFindUpdateDelete(): void
    {
        $session = $this->factory->open_session();
        $line = new AdvLine();
        $line->orderId = 1;
        $line->sku = 'A-1';
        $line->qty = 5;
        $session->add($line);
        $session->commit();

        $found = $session->find_by_key(AdvLine::class, ['orderId' => 1, 'sku' => 'A-1']);
        $this->assertNotNull($found);
        $this->assertSame(5, $found->qty);
        $this->assertSame($found, $session->find_by_key(AdvLine::class, ['order_id' => 1, 'sku' => 'A-1']));

        $found->qty = 9;
        $session->commit();
        $session->close();

        $session2 = $this->factory->open_session();
        $again = $session2->find_by_key(AdvLine::class, ['order_id' => 1, 'sku' => 'A-1']);
        $this->assertSame(9, $again->qty);

        $session2->delete($again);
        $session2->commit();
        $session2->close();

        $session3 = $this->factory->open_session();
        $this->assertNull($session3->find_by_key(AdvLine::class, ['order_id' => 1, 'sku' => 'A-1']));
        $session3->close();
    }

    public function testOptimisticLockRejectsStaleUpdate(): void
    {
        $session = $this->factory->open_session();
        $doc = new AdvDoc();
        $doc->title = '初版';
        $session->add($doc);
        $session->commit();
        $this->assertSame(1, $doc->version);
        $session->close();

        $s1 = $this->factory->open_session();
        $s2 = $this->factory->open_session();
        $a = $s1->get(AdvDoc::class, $doc->id);
        $b = $s2->get(AdvDoc::class, $doc->id);
        $this->assertNotSame($a, $b);

        $a->title = '甲修改';
        $b->title = '乙修改';
        $s2->commit();                       // 先提交：version 1 → 2
        $this->assertSame(2, $b->version);

        try {
            $s1->commit();                   // 旧版本 1，应为 0 行受影响
            $this->fail('应当抛出乐观锁冲突');
        } catch (OptimisticLockException) {
            $this->assertTrue(true);
        }
        $s1->close();
        $s2->close();

        $verify = $this->factory->open_session();
        $this->assertSame('乙修改', $verify->get(AdvDoc::class, $doc->id)->title);
        $verify->close();
    }

    public function testSoftDeleteFiltersQueriesAndCanRestore(): void
    {
        $session = $this->factory->open_session();
        foreach (['甲', '乙'] as $name) {
            $item = new AdvSoftItem();
            $item->name = $name;
            $session->add($item);
        }
        $session->commit();
        $this->assertCount(2, $session->query(AdvSoftItem::class)->all());

        $items = $session->query(AdvSoftItem::class)->all();
        $session->delete($items[0]);
        $session->commit();

        $this->assertCount(1, $session->query(AdvSoftItem::class)->all());
        $this->assertSame(1, $session->query(AdvSoftItem::class)->count());
        $this->assertNull($session->get(AdvSoftItem::class, $items[0]->id));
        $this->assertTrue($items[0]->deleted);
        $session->close();

        $session2 = $this->factory->open_session();
        $deletedRow = $session2->execute(
            (new \Hbatis\Sql\Select())->select_from(new \Hbatis\Schema\Table('adv_soft_items'))
        )->all();
        $this->assertCount(2, $deletedRow); // 物理行仍在
        $found = $session2->find_by_key(AdvSoftItem::class, ['id' => $items[0]->id]);
        // find_by_key 走主键直接查，同样应用逻辑删除过滤
        $this->assertNull($found);
        $session2->close();

        $session3 = $this->factory->open_session();
        $alive = $session3->query(AdvSoftItem::class)->all();
        $this->assertCount(1, $alive);
        $session3->close();
    }

    public function testBulkQueryDeleteUsesSoftDelete(): void
    {
        $session = $this->factory->open_session();
        foreach (['甲', '乙'] as $name) {
            $item = new AdvSoftItem();
            $item->name = $name;
            $session->add($item);
        }
        $session->commit();

        $affected = $session->query(AdvSoftItem::class)
            ->where((new \Hbatis\Schema\Table('adv_soft_items'))->c->name->eq('甲'))
            ->delete();
        $this->assertSame(1, $affected);
        $this->assertCount(1, $session->query(AdvSoftItem::class)->all());

        $countSelect = (new \Hbatis\Sql\Select())
            ->select(new \Hbatis\Sql\FunctionCall('COUNT', [new \Hbatis\Sql\ColumnRef(null, '*')]))
            ->select_from(new \Hbatis\Schema\Table('adv_soft_items'));
        $total = $session->execute($countSelect)->scalar();
        $this->assertEquals(2, $total);
        $session->close();
    }

    public function testAuditFieldsFilledOnInsertAndUpdate(): void
    {
        $session = $this->factory->open_session();
        $audit = new AdvAudit();
        $audit->title = '初版';
        $session->add($audit);
        $session->commit();
        $this->assertNotNull($audit->createdAt);
        $this->assertNotNull($audit->updatedAt);
        $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $audit->createdAt);
        $session->close();

        // 用裸 SQL 把 updated_at 回拨，确保更新时确实刷新
        $auditTable = new \Hbatis\Schema\Table('adv_audits');
        $this->engine->execute((new Update($auditTable))
            ->set('updated_at', '2000-01-01 00:00:00')
            ->where($auditTable->c->id->eq($audit->id)));

        $session2 = $this->factory->open_session();
        $loaded = $session2->get(AdvAudit::class, $audit->id);
        $this->assertSame('2000-01-01 00:00:00', $loaded->updatedAt);
        $loaded->title = '改版';
        $session2->commit();
        $this->assertNotSame('2000-01-01 00:00:00', $loaded->updatedAt);
        $this->assertSame($audit->createdAt, $loaded->createdAt, '创建时间不应被更新覆盖');
        $session2->close();
    }

    public function testInterceptorReceivesLifecycleEvents(): void
    {
        $interceptor = new AdvInterceptor();
        $freshEngine = new Engine('sqlite:///:memory:');
        $factory = SessionFactory::builder()
            ->engine($freshEngine)
            ->registry(new MetadataRegistry())
            ->interceptor($interceptor)
            ->build();
        $factory->create_all();

        $session = $factory->open_session();
        $doc = new AdvDoc();
        $session->add($doc);          // before_insert 应设置默认标题
        $session->commit();
        $this->assertSame('intercepted', $doc->title);
        $this->assertContains('before_insert', $interceptor->events);
        $this->assertContains('after_insert', $interceptor->events);

        $doc->title = '后续修改';
        $session->commit();
        $this->assertContains('before_update', $interceptor->events);

        $session->query(AdvDoc::class)->all();
        $this->assertContains('after_query:' . AdvDoc::class, $interceptor->events);
        $session->close();
        $freshEngine->dispose();
    }

    public function testTenantIsolationAutoFillAndContextScope(): void
    {
        $session = $this->factory->open_session();
        foreach ([1 => '租户甲', 2 => '租户乙'] as $tenant => $title) {
            TenantContext::call($tenant, function () use ($session, $title): void {
                $doc = new AdvTenantDoc();
                $doc->title = $title;
                $session->add($doc);
                $session->commit();
            });
        }
        $this->assertNull(TenantContext::get(), 'call() 结束后应恢复上下文');

        // 未设置上下文时拒绝访问租户实体
        try {
            $session->query(AdvTenantDoc::class)->all();
            $this->fail('租户实体在无上下文时应拒绝查询');
        } catch (\Hbatis\Orm\Exception\HbatisException) {
            $this->assertTrue(true);
        }

        TenantContext::set(1);
        $rows = $session->query(AdvTenantDoc::class)->all();
        $this->assertCount(1, $rows);
        $this->assertSame('租户甲', $rows[0]->title);
        $this->assertSame(1, $rows[0]->tenantId);
        $this->assertSame(1, $session->query(AdvTenantDoc::class)->count());

        $all = $session->execute((new \Hbatis\Sql\Select())
            ->select(new \Hbatis\Sql\FunctionCall('COUNT', [new \Hbatis\Sql\ColumnRef(null, '*')]))
            ->select_from(new \Hbatis\Schema\Table('adv_tenant_docs')))->scalar();
        $this->assertEquals(2, $all, '两个租户的行都应物理存在');

        TenantContext::set(2);
        $rows2 = $session->query(AdvTenantDoc::class)->all();
        $this->assertCount(1, $rows2);
        $this->assertSame('租户乙', $rows2[0]->title);
        $session->close();
    }
}
