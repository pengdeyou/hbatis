<?php

declare(strict_types=1);

namespace Hbatis\Orm;

use Hbatis\Engine;

/**
 * 会话工厂。
 *
 * <pre>{@code
 * $factory = SessionFactory::builder()->engine($engine)->build();
 * $session = $factory->open_session();
 * }</pre>
 */
class SessionFactory
{
    /**
     * @param \Hbatis\Orm\Interceptor\SessionInterceptor[] $interceptors
     */
    public function __construct(
        private Engine $engine,
        private MetadataRegistry $registry,
        private array $interceptors = [],
    ) {
    }

    /** 构造器。 */
    public static function builder(): SessionFactoryBuilder
    {
        return new SessionFactoryBuilder();
    }

    /** 便捷构造。 */
    public static function of(Engine $engine, ?MetadataRegistry $registry = null): self
    {
        return new SessionFactory($engine, $registry ?? Model::registry());
    }

    public function getEngine(): Engine
    {
        return $this->engine;
    }

    public function getRegistry(): MetadataRegistry
    {
        return $this->registry;
    }

    /** 打开会话。 */
    public function open_session(): Session
    {
        return new Session($this->engine, $this->registry, $this->interceptors);
    }

    /** 按实体元数据建表（含 JOINED 子表、SINGLE_TABLE 列合并）。 */
    public function create_all(): void
    {
        $columnsByTable = [];
        foreach ($this->registry->discover() as $entity) {
            foreach ($entity->physical_tables() as $tableName => $table) {
                foreach ($table->getColumns() as $column) {
                    $columnsByTable[$tableName][$column->name] = $column;
                }
            }
        }
        $schema = new \Hbatis\Schema\MetaData();
        foreach ($columnsByTable as $tableName => $columns) {
            $table = new \Hbatis\Schema\Table($tableName);
            foreach ($columns as $column) {
                $table->append_column($column);
            }
            $schema->add_table($table);
        }
        $schema->create_all($this->engine);
    }
}
