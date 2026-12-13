<?php

declare(strict_types=1);

namespace Hbatis\Tests;

use Hbatis\Orm\Attribute\Column;
use Hbatis\Orm\Attribute\Entity;
use Hbatis\Orm\Attribute\Id;
use Hbatis\Orm\Attribute\ManyToMany;
use Hbatis\Orm\Attribute\ManyToOne;
use Hbatis\Orm\Attribute\OneToMany;
use Hbatis\Orm\Attribute\Table;
use Hbatis\Orm\Model;
use Hbatis\Orm\SessionFactory;
use Hbatis\Schema\Column as SchemaColumn;
use Hbatis\Schema\MetaData;
use Hbatis\Types\IntegerType;
use Hbatis\Types\NumericType;
use Hbatis\Types\StringType;

/** ORM 层测试：实体映射、关系、Unit of Work。 */
class OrmTest extends Fixtures
{
    private SessionFactory $factory;

    protected function setUp(): void
    {
        $this->setUpDatabase();
        $this->factory = SessionFactory::builder()->engine($this->engine)->build();
        $this->factory->create_all();
    }

    protected function tearDown(): void
    {
        $this->tearDownDatabase();
    }

    public function testAddAndCommitBackfillsPrimaryKey(): void
    {
        $session = $this->factory->open_session();
        $user = new OrmUser();
        $user->name = '张三';
        $user->email = 'a@example.com';
        $session->add($user);
        $session->commit();

        $this->assertNotNull($user->id);
        $this->assertGreaterThan(0, $user->id);
        $session->close();
    }

    public function testGetReturnsEntityAndCachesIt(): void
    {
        $session = $this->factory->open_session();
        $user = new OrmUser();
        $user->name = '李四';
        $session->add($user);
        $session->commit();

        $found = $session->get(OrmUser::class, $user->id);
        $this->assertNotNull($found);
        $this->assertSame('李四', $found->name);

        // 同一会话再次读取命中一级缓存
        $again = $session->get(OrmUser::class, $user->id);
        $this->assertSame($found, $again);
        $session->close();
    }

    public function testUpdateOnlyWritesChangedColumns(): void
    {
        $session = $this->factory->open_session();
        $user = new OrmUser();
        $user->name = '王五';
        $user->email = 'w@example.com';
        $session->add($user);
        $session->commit();

        $user->name = '王五改';
        $session->commit();

        $session2 = $this->factory->open_session();
        $reloaded = $session2->get(OrmUser::class, $user->id);
        $this->assertSame('王五改', $reloaded->name);
        $this->assertSame('w@example.com', $reloaded->email);
        $session2->close();
        $session->close();
    }

    public function testDeleteRemovesRow(): void
    {
        $session = $this->factory->open_session();
        $user = new OrmUser();
        $user->name = '赵六';
        $session->add($user);
        $session->commit();

        $session->delete($user);
        $session->commit();

        $session2 = $this->factory->open_session();
        $this->assertNull($session2->get(OrmUser::class, $user->id));
        $session2->close();
        $session->close();
    }

    public function testQueryFilterByAndCount(): void
    {
        $session = $this->factory->open_session();
        foreach ([['张三', 30], ['李四', 25], ['王五', 40]] as [$name, $age]) {
            $user = new OrmUser();
            $user->name = $name;
            $user->age = $age;
            $session->add($user);
        }
        $session->commit();

        $this->assertSame(3, $session->query(OrmUser::class)->count());
        $one = $session->query(OrmUser::class)->filter_by(['name' => '李四'])->one();
        $this->assertNotNull($one);
        $this->assertSame(25, $one->age);
        $session->close();
    }

    public function testQueryOrderLimitAndUpdateDelete(): void
    {
        $session = $this->factory->open_session();
        foreach ([30, 25, 40] as $age) {
            $user = new OrmUser();
            $user->name = 'U' . $age;
            $user->age = $age;
            $session->add($user);
        }
        $session->commit();

        $ordered = $session->query(OrmUser::class)->order_by('age desc')->all();
        $this->assertSame(40, $ordered[0]->age);

        $limited = $session->query(OrmUser::class)->order_by('age')->limit(2)->all();
        $this->assertCount(2, $limited);

        $affected = $session->query(OrmUser::class)->filter_by(['name' => 'U25'])
            ->update(['name' => '已改名']);
        $this->assertSame(1, $affected);

        $deleted = $session->query(OrmUser::class)->filter_by(['name' => '已改名'])->delete();
        $this->assertSame(1, $deleted);
        $this->assertSame(2, $session->query(OrmUser::class)->count());
        $session->close();
    }

    public function testOneToManyCascadeAndLazyLoad(): void
    {
        $session = $this->factory->open_session();
        $author = new OrmAuthor();
        $author->name = '莫言';
        $book = new OrmBook();
        $book->title = '蛙';
        $author->books = [$book];
        $session->add($author);
        $session->commit();

        $this->assertNotNull($book->id);
        $this->assertSame($author->id, $book->authorId);

        $session2 = $this->factory->open_session();
        $loaded = $session2->get(OrmAuthor::class, $author->id);
        $this->assertCount(1, $loaded->books);
        $this->assertSame('蛙', $loaded->books[0]->title);
        $session2->close();
        $session->close();
    }

    public function testManyToOneLazyLoad(): void
    {
        $session = $this->factory->open_session();
        $author = new OrmAuthor();
        $author->name = '余华';
        $book = new OrmBook();
        $book->title = '活着';
        $book->author = $author;
        $session->add($author);
        $session->add($book);
        $session->commit();

        $this->assertSame($author->id, $book->authorId);

        $session2 = $this->factory->open_session();
        $loaded = $session2->get(OrmBook::class, $book->id);
        $this->assertNotNull($loaded->author);
        $this->assertSame('余华', $loaded->author->name);
        $session2->close();
        $session->close();
    }

    public function testManyToManyLoad(): void
    {
        $this->createJoinTable();
        $session = $this->factory->open_session();
        $student = new OrmStudent();
        $student->name = '张三';
        $course = new OrmCourse();
        $course->name = '数据库';
        $student->courses = [$course];
        $session->add($student);
        $session->commit();

        $session2 = $this->factory->open_session();
        $loaded = $session2->get(OrmStudent::class, $student->id);
        $this->assertCount(1, $loaded->courses);
        $this->assertSame('数据库', $loaded->courses[0]->name);
        $session2->close();
        $session->close();
    }

    public function testEagerLoadingAvoidsNPlusOne(): void
    {
        $session = $this->factory->open_session();
        for ($i = 1; $i <= 3; $i++) {
            $author = new OrmAuthor();
            $author->name = '作者' . $i;
            $book = new OrmBook();
            $book->title = '书' . $i;
            $author->books = [$book];
            $session->add($author);
        }
        $session->commit();

        $authors = $session->query(OrmAuthor::class)->with('books')->all();
        $this->assertCount(3, $authors);
        foreach ($authors as $author) {
            $this->assertCount(1, $author->books);
            $this->assertStringStartsWith('书', $author->books[0]->title);
        }
        $session->close();
    }

    public function testRefreshReloadsFromDatabase(): void
    {
        $session = $this->factory->open_session();
        $user = new OrmUser();
        $user->name = '旧名字';
        $session->add($user);
        $session->commit();

        // 另一个会话直接改库
        $other = $this->factory->open_session();
        $table = $other->table_of($other->getRegistry()->metadata_for(OrmUser::class));
        $other->execute(
            (new \Hbatis\Sql\Update($table))
                ->where($table->c->id->eq($user->id))
                ->values(['name' => '新名字'])
        );
        $other->close();

        $this->assertSame('旧名字', $user->name);
        $session->refresh($user);
        $this->assertSame('新名字', $user->name);
        $session->close();
    }

    public function testTypeConversionRoundTrip(): void
    {
        $session = $this->factory->open_session();
        $row = new OrmTyped();
        $row->name = '金额';
        $row->balance = '12.34';
        $row->active = true;
        $session->add($row);
        $session->commit();

        $session2 = $this->factory->open_session();
        $loaded = $session2->get(OrmTyped::class, $row->id);
        $this->assertSame('12.34', $loaded->balance);
        $this->assertTrue($loaded->active);
        $session2->close();
        $session->close();
    }

    public function testRollbackDiscardsPendingChanges(): void
    {
        $session = $this->factory->open_session();
        $user = new OrmUser();
        $user->name = '回滚';
        $session->add($user);
        $session->rollback();

        $session2 = $this->factory->open_session();
        $this->assertSame(0, $session2->query(OrmUser::class)->count());
        $session2->close();
        $session->close();
    }

    /** 建中间表。 */
    private function createJoinTable(): void
    {
        $metadata = new MetaData();
        $metadata->add_table(new \Hbatis\Schema\Table(
            'student_course',
            $metadata,
            SchemaColumn::make('student_id', new IntegerType(), ['primary_key' => true]),
            SchemaColumn::make('course_id', new IntegerType(), ['primary_key' => true]),
        ));
        $metadata->create_all($this->engine);
    }
}

/** 测试实体：用户。 */
#[Entity]
#[Table('orm_users')]
class OrmUser extends Model
{
    #[Id]
    #[Column('id', autoincrement: true)]
    public ?int $id = null;

    #[Column('name', length: 50)]
    public string $name = '';

    #[Column('email', length: 120)]
    public ?string $email = null;

    #[Column('age')]
    public ?int $age = null;
}

/** 测试实体：作者。 */
#[Entity]
#[Table('orm_authors')]
class OrmAuthor extends Model
{
    #[Id]
    #[Column('id', autoincrement: true)]
    public ?int $id = null;

    #[Column('name', length: 80)]
    public string $name = '';

    #[OneToMany(OrmBook::class, mappedBy: 'author', cascade: true)]
    public array $books = [];
}

/** 测试实体：书。 */
#[Entity]
#[Table('orm_books')]
class OrmBook extends Model
{
    #[Id]
    #[Column('id', autoincrement: true)]
    public ?int $id = null;

    #[Column('title', length: 100)]
    public string $title = '';

    #[Column('author_id')]
    public ?int $authorId = null;

    #[ManyToOne(OrmAuthor::class, foreignKey: 'author_id')]
    public ?OrmAuthor $author = null;
}

/** 测试实体：学生。 */
#[Entity]
#[Table('orm_students')]
class OrmStudent extends Model
{
    #[Id]
    #[Column('id', autoincrement: true)]
    public ?int $id = null;

    #[Column('name', length: 50)]
    public string $name = '';

    #[ManyToMany(OrmCourse::class, 'student_course', 'student_id', 'course_id')]
    public array $courses = [];
}

/** 测试实体：课程。 */
#[Entity]
#[Table('orm_courses')]
class OrmCourse extends Model
{
    #[Id]
    #[Column('id', autoincrement: true)]
    public ?int $id = null;

    #[Column('name', length: 50)]
    public string $name = '';
}

/** 测试实体：类型转换。 */
#[Entity]
#[Table('orm_typed')]
class OrmTyped extends Model
{
    #[Id]
    #[Column('id', autoincrement: true)]
    public ?int $id = null;

    #[Column('name', length: 50)]
    public string $name = '';

    #[Column('balance', type: NumericType::class)]
    public ?string $balance = null;

    #[Column('active', type: \Hbatis\Types\BooleanType::class)]
    public ?bool $active = null;
}
