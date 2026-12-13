<?php

declare(strict_types=1);

namespace Hbatis\Orm;

use Hbatis\Orm\Exception\HbatisException;

/**
 * 实体基类。
 *
 * <p>对应 PyBatis 的 {@code declarative_base()}：继承本类并标注 {@code #[Entity]} 即可。</p>
 *
 * <pre>{@code
 * #[Entity]
 * #[Table('users')]
 * class User extends Model {
 *     #[Id]
 *     #[Column('id', autoincrement: true)]
 *     public ?int $id = null;
 *
 *     #[Column('name', length: 50)]
 *     public string $name = '';
 * }
 * }</pre>
 */
abstract class Model
{
    /** 共享的元数据注册表。 */
    protected static ?MetadataRegistry $registry = null;

    /** @var array<string, mixed> 已加载的关系 */
    private array $loadedRelations = [];

    /** 绑定的会话（用于懒加载）。 */
    protected ?Session $__session = null;

    /** 元数据注册表（所有实体共享）。 */
    public static function registry(): MetadataRegistry
    {
        if (static::$registry === null) {
            static::$registry = new MetadataRegistry();
        }
        return static::$registry;
    }

    /** 实体元数据。 */
    public static function metadata(): EntityMetadata
    {
        return static::registry()->metadata_for(static::class);
    }

    /**
     * 懒加载关系属性。
     */
    public function __get(string $name): mixed
    {
        if (array_key_exists($name, $this->loadedRelations)) {
            return $this->loadedRelations[$name];
        }
        $metadata = static::metadata();
        $relationship = $metadata->getRelationship($name);
        if ($relationship === null) {
            throw HbatisException::mappingError(
                '实体 ' . static::class . ' 没有属性或关系：' . $name);
        }
        if ($this->__session === null) {
            throw HbatisException::invalidTransactionState(
                '会话已关闭，无法加载关系：' . $name);
        }
        $value = $this->__session->load_relationship($this, $relationship);
        $this->loadedRelations[$name] = $value;
        return $value;
    }

    /** 记录已加载的关系值。 */
    public function set_loaded_relation(string $name, mixed $value): void
    {
        $this->loadedRelations[$name] = $value;
    }

    /** 绑定会话。 */
    public function bind_session(?Session $session): void
    {
        $this->__session = $session;
    }

    /** 是否已加载关系。 */
    public function is_relationship_loaded(string $name): bool
    {
        return array_key_exists($name, $this->loadedRelations);
    }

    /** 清空已加载关系（用于 refresh）。 */
    public function clear_loaded_relations(): void
    {
        $this->loadedRelations = [];
    }
}
