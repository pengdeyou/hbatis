<?php

declare(strict_types=1);

namespace Hbatis\Schema;

use Hbatis\Sql\ColumnRef;

/** 表定义。 */
class Table
{
    /** 列访问器：{@code $table->c->id}。 */
    public ColumnCollection $c;

    /** 表别名（{@code alias()} 产生）。 */
    public ?string $alias = null;

    /** @var Column[] */
    private array $columns = [];

    /** @var Index[] */
    private array $indexes = [];

    /** @var UniqueConstraint[] */
    private array $uniqueConstraints = [];

    /** @var CheckConstraint[] */
    private array $checkConstraints = [];

    public function __construct(
        public string $name,
        public ?MetaData $metadata = null,
        Column ...$columns
    ) {
        $this->c = new ColumnCollection($this);
        foreach ($columns as $column) {
            $this->append_column($column);
        }
        // 与 PyBatis 一致：Table 构造时自动登记到 MetaData
        $this->metadata?->add_table($this);
    }

    /** 追加列。 */
    public function append_column(Column $column): self
    {
        $this->columns[] = $column;
        return $this;
    }

    /** 追加索引。 */
    public function add_index(Index $index): self
    {
        $this->indexes[] = $index;
        return $this;
    }

    /** 追加唯一约束。 */
    public function add_unique_constraint(UniqueConstraint $constraint): self
    {
        $this->uniqueConstraints[] = $constraint;
        return $this;
    }

    /** 追加检查约束。 */
    public function add_check_constraint(CheckConstraint $constraint): self
    {
        $this->checkConstraints[] = $constraint;
        return $this;
    }

    /** @return Column[] */
    public function getColumns(): array
    {
        return $this->columns;
    }

    /** @return string[] */
    public function getColumnNames(): array
    {
        return array_map(static fn (Column $c): string => $c->name, $this->columns);
    }

    public function findColumn(string $name): ?Column
    {
        foreach ($this->columns as $column) {
            if ($column->name === $name) {
                return $column;
            }
        }
        return null;
    }

    /** @return Index[] */
    public function getIndexes(): array
    {
        return $this->indexes;
    }

    /** @return UniqueConstraint[] */
    public function getUniqueConstraints(): array
    {
        return $this->uniqueConstraints;
    }

    /** @return CheckConstraint[] */
    public function getCheckConstraints(): array
    {
        return $this->checkConstraints;
    }

    /** 主键列。 */
    public function getPrimaryKey(): ?Column
    {
        foreach ($this->columns as $column) {
            if ($column->primaryKey) {
                return $column;
            }
        }
        return null;
    }

    /** 全部外键。 */
    public function getForeignKeys(): array
    {
        $keys = [];
        foreach ($this->columns as $column) {
            if ($column->foreignKey !== null) {
                $keys[] = $column->foreignKey;
            }
        }
        return $keys;
    }

    /** 表别名（返回副本，原表不变）。 */
    public function alias(string $alias): self
    {
        $copy = clone $this;
        $copy->alias = $alias;
        $copy->c = new ColumnCollection($copy);
        return $copy;
    }

    /** 表的引用（用于 FROM 子句）。 */
    public function getRef(): string
    {
        return $this->alias ?? $this->name;
    }

    /** 列引用。 */
    public function column(string $name): ColumnRef
    {
        return new ColumnRef($this, $name);
    }
}
