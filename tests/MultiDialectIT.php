<?php

declare(strict_types=1);

namespace Hbatis\Tests;

use Hbatis\Engine;
use Hbatis\Orm\Attribute\Column;
use Hbatis\Orm\Attribute\Entity;
use Hbatis\Orm\Attribute\Id;
use Hbatis\Orm\Attribute\Table;
use Hbatis\Orm\Model;
use Hbatis\Orm\SessionFactory;
use Hbatis\Schema\Column as SchemaColumn;
use Hbatis\Schema\MetaData;
use Hbatis\Types\BooleanType;
use Hbatis\Types\IntegerType;
use Hbatis\Types\NumericType;
use Hbatis\Types\StringType;

use PHPUnit\Framework\Attributes\DataProvider;

use function Hbatis\insert;
use function Hbatis\select;

/**
 * 多方言集成测试：MySQL / PostgreSQL / SQLite 真实数据库。
 *
 * <p>数据库不可用时自动跳过，保证没有这些服务的机器上构建依旧通过。</p>
 */
class MultiDialectIT extends \PHPUnit\Framework\TestCase
{
    /** @return array<string, array{url: string, user: ?string, password: ?string, dialect: string}> */
    public static function targets(): array
    {
        return [
            'mysql' => [
                'url' => getenv('HBATIS_IT_MYSQL_URL') ?: 'mysql://root:secret@127.0.0.1:53306/testdb',
                'user' => 'root',
                'password' => 'secret',
                'dialect' => 'mysql',
            ],
            'postgres' => [
                'url' => getenv('HBATIS_IT_POSTGRES_URL') ?: 'postgres://postgres:secret@127.0.0.1:55432/testdb',
                'user' => 'postgres',
                'password' => 'secret',
                'dialect' => 'postgresql',
            ],
            'sqlite' => [
                'url' => getenv('HBATIS_IT_SQLITE_URL') ?: 'sqlite:///:memory:',
                'user' => null,
                'password' => null,
                'dialect' => 'sqlite',
            ],
        ];
    }

    /** @return array<string, array{0: string}> */
    public static function targetProvider(): array
    {
        $data = [];
        foreach (self::targets() as $id => $config) {
            $data[$id] = [$id];
        }
        return $data;
    }

    private function connect(string $id): ?Engine
    {
        $config = self::targets()[$id];
        try {
            $engine = new Engine($config['url']);
            $connection = $engine->connect();
            $connection->pdo()->query('SELECT 1');
            $connection->close();
            return $engine;
        } catch (\Throwable $e) {
            $this->markTestSkipped('数据库不可用：' . $id . '（' . $e->getMessage() . '）');
            return null;
        }
    }

    #[DataProvider('targetProvider')]
    public function testCoreCrudRoundTrip(string $id): void
    {
        $engine = $this->connect($id);
        if ($engine === null) {
            return;
        }
        $metadata = new MetaData();
        $users = new \Hbatis\Schema\Table(
            'it_users',
            $metadata,
            SchemaColumn::make('id', new IntegerType(), ['primary_key' => true, 'autoincrement' => true]),
            SchemaColumn::make('name', new StringType(50), ['nullable' => false]),
            SchemaColumn::make('balance', new NumericType(10, 2)),
            SchemaColumn::make('active', new BooleanType(), ['default' => true]),
        );
        $metadata->drop_all($engine);
        $metadata->create_all($engine);

        $result = $engine->execute(insert($users)->values([
            'name' => '张三',
            'balance' => '99.50',
            'active' => 1,
        ]));
        $this->assertNotNull($result->lastInsertId());

        $rows = $engine->execute(select($users)->where($users->c->name->eq('张三')))->all();
        $this->assertCount(1, $rows);
        $this->assertSame('张三', $rows[0]['name']);
        $this->assertSame(99.50, (float) $rows[0]['balance']);

        $engine->execute(
            (new \Hbatis\Sql\Update($users))->where($users->c->name->eq('张三'))->values(['name' => '李四'])
        );
        $rows = $engine->execute(select($users)->where($users->c->name->eq('李四')))->all();
        $this->assertCount(1, $rows);

        $deleted = $engine->execute((new \Hbatis\Sql\Delete($users))->where($users->c->name->eq('李四')))->rowCount();
        $this->assertSame(1, $deleted);
        $this->assertCount(0, $engine->execute(select($users))->all());
        $engine->dispose();
    }

    #[DataProvider('targetProvider')]
    public function testOrmRoundTrip(string $id): void
    {
        $engine = $this->connect($id);
        if ($engine === null) {
            return;
        }
        // 独立注册表：避免进程内其它测试实体干扰
        $registry = new \Hbatis\Orm\MetadataRegistry();
        $registry->register(ItUser::class);
        $factory = SessionFactory::builder()->engine($engine)->registry($registry)->build();

        $metadata = new MetaData();
        $metadata->add_table(new \Hbatis\Schema\Table(
            'it_orm_users',
            $metadata,
            SchemaColumn::make('id', new IntegerType(), ['primary_key' => true, 'autoincrement' => true]),
            SchemaColumn::make('name', new StringType(50)),
            SchemaColumn::make('balance', new NumericType(10, 2)),
        ));
        $metadata->drop_all($engine);
        $metadata->create_all($engine);

        $session = $factory->open_session();
        $user = new ItUser();
        $user->name = '王五';
        $user->balance = '10.20';
        $session->add($user);
        $session->commit();
        $this->assertNotNull($user->id);

        $session2 = $factory->open_session();
        $found = $session2->get(ItUser::class, $user->id);
        $this->assertNotNull($found);
        $this->assertSame('王五', $found->name);
        $this->assertSame(10.20, (float) $found->balance);
        $session2->close();
        $session->close();
        $engine->dispose();
    }
}

/** 集成测试实体。 */
#[Entity]
#[Table('it_orm_users')]
class ItUser extends Model
{
    #[Id]
    #[Column('id', autoincrement: true)]
    public ?int $id = null;

    #[Column('name', length: 50)]
    public string $name = '';

    #[Column('balance', type: NumericType::class)]
    public ?string $balance = null;
}
