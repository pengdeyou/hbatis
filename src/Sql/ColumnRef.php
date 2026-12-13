<?php

declare(strict_types=1);

namespace Hbatis\Sql;

use Hbatis\Schema\Table;
use Hbatis\Types\Type;

/**
 * 列引用。
 *
 * <p>对应 PyBatis 的 {@code users.c.id}；PHP 不支持运算符重载，
 * 因此比较运算使用显式方法：{@code $users->c->id->eq(5)}。</p>
 */
class ColumnRef implements SqlElement
{
    private ?string $label = null;

    public function __construct(
        private ?Table $table,
        private string $name,
        private ?string $tableAlias = null,
    ) {
    }

    public function getTable(): ?Table
    {
        return $this->table;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function getLabel(): ?string
    {
        return $this->label;
    }

    /** 设置别名（{@code AS}）。 */
    public function label(string $label): self
    {
        $copy = clone $this;
        $copy->label = $label;
        return $copy;
    }

    /** 绑定的列类型（若可解析）。 */
    public function getType(): ?Type
    {
        return $this->table?->findColumn($this->name)?->type;
    }

    // ---------- 比较 ----------

    public function eq(mixed $value): BinaryExpression
    {
        return $this->binary('=', $value);
    }

    public function ne(mixed $value): BinaryExpression
    {
        return $this->binary('<>', $value);
    }

    public function gt(mixed $value): BinaryExpression
    {
        return $this->binary('>', $value);
    }

    public function ge(mixed $value): BinaryExpression
    {
        return $this->binary('>=', $value);
    }

    public function lt(mixed $value): BinaryExpression
    {
        return $this->binary('<', $value);
    }

    public function le(mixed $value): BinaryExpression
    {
        return $this->binary('<=', $value);
    }

    public function like(string $pattern): BinaryExpression
    {
        return $this->binary('LIKE', $pattern);
    }

    public function not_like(string $pattern): BinaryExpression
    {
        return $this->binary('NOT LIKE', $pattern);
    }

    /** 模糊匹配：自动补 %。 */
    public function contains(string $keyword): BinaryExpression
    {
        return $this->like('%' . $keyword . '%');
    }

    public function starts_with(string $prefix): BinaryExpression
    {
        return $this->like($prefix . '%');
    }

    public function ends_with(string $suffix): BinaryExpression
    {
        return $this->like('%' . $suffix);
    }

    /** IN 条件（值集合或子查询）。 */
    public function in(array|ColumnRef|Select $values): BinaryExpression
    {
        if ($values instanceof ColumnRef || $values instanceof Select) {
            return new BinaryExpression($this, 'IN', $values);
        }
        $list = new ValueList();
        foreach ($values as $value) {
            $list->add($value instanceof SqlElement ? $value : BindParameter::of($value, $this->getType()));
        }
        return new BinaryExpression($this, 'IN', $list);
    }

    /** NOT IN 条件。 */
    public function not_in(array|ColumnRef|Select $values): BinaryExpression
    {
        return $this->in($values)->negate();
    }

    /** BETWEEN 条件。 */
    public function between(mixed $low, mixed $high): BetweenExpression
    {
        return new BetweenExpression($this, $low, $high, false, $this->getType());
    }

    /** NOT BETWEEN 条件。 */
    public function not_between(mixed $low, mixed $high): BetweenExpression
    {
        return new BetweenExpression($this, $low, $high, true, $this->getType());
    }

    public function is_null(): UnaryExpression
    {
        return UnaryExpression::postfix('IS NULL', $this);
    }

    public function is_not_null(): UnaryExpression
    {
        return UnaryExpression::postfix('IS NOT NULL', $this);
    }

    // ---------- 聚合 ----------

    /** {@code COUNT(col)}。 */
    public function count(bool $distinct = false): FunctionCall
    {
        return new FunctionCall('count', [$this], $distinct);
    }

    /** {@code SUM(col)}。 */
    public function sum(): FunctionCall
    {
        return new FunctionCall('sum', [$this]);
    }

    /** {@code AVG(col)}。 */
    public function avg(): FunctionCall
    {
        return new FunctionCall('avg', [$this]);
    }

    /** {@code MIN(col)}。 */
    public function min(): FunctionCall
    {
        return new FunctionCall('min', [$this]);
    }

    /** {@code MAX(col)}。 */
    public function max(): FunctionCall
    {
        return new FunctionCall('max', [$this]);
    }

    // ---------- 算术 ----------

    /** {@code col + value}。 */
    public function plus(mixed $value): BinaryExpression
    {
        return $this->arithmetic('+', $value);
    }

    /** {@code col - value}。 */
    public function minus(mixed $value): BinaryExpression
    {
        return $this->arithmetic('-', $value);
    }

    /** {@code col * value}。 */
    public function multiply(mixed $value): BinaryExpression
    {
        return $this->arithmetic('*', $value);
    }

    /** {@code col / value}。 */
    public function divide(mixed $value): BinaryExpression
    {
        return $this->arithmetic('/', $value);
    }

    private function arithmetic(string $operator, mixed $value): BinaryExpression
    {
        $right = $value instanceof SqlElement ? $value : BindParameter::of($value, $this->getType());
        return new BinaryExpression($this, $operator, $right);
    }

    // ---------- 窗口函数 ----------

    /** {@code ROW_NUMBER() OVER (...)}。 */
    public function row_number(): FunctionCall
    {
        return new FunctionCall('row_number', []);
    }

    /** {@code RANK() OVER (...)}。 */
    public function rank(): FunctionCall
    {
        return new FunctionCall('rank', []);
    }

    /** {@code DENSE_RANK() OVER (...)}。 */
    public function dense_rank(): FunctionCall
    {
        return new FunctionCall('dense_rank', []);
    }

    /** {@code NTILE(n) OVER (...)}。 */
    public function ntile(int $buckets): FunctionCall
    {
        return new FunctionCall('ntile', [BindParameter::of($buckets)]);
    }

    /** {@code LAG(col[, offset]) OVER (...)}。 */
    public function lag(int $offset = 1): FunctionCall
    {
        return new FunctionCall('lag', [$this, BindParameter::of($offset)]);
    }

    /** {@code LEAD(col[, offset]) OVER (...)}。 */
    public function lead(int $offset = 1): FunctionCall
    {
        return new FunctionCall('lead', [$this, BindParameter::of($offset)]);
    }

    /** {@code FIRST_VALUE(col) OVER (...)}。 */
    public function first_value(): FunctionCall
    {
        return new FunctionCall('first_value', [$this]);
    }

    /** {@code LAST_VALUE(col) OVER (...)}。 */
    public function last_value(): FunctionCall
    {
        return new FunctionCall('last_value', [$this]);
    }

    /** 排序：升序。 */
    public function asc(): OrderByElement
    {
        return new OrderByElement($this, true);
    }

    /** 排序：降序。 */
    public function desc(): OrderByElement
    {
        return new OrderByElement($this, false);
    }

    private function binary(string $operator, mixed $value): BinaryExpression
    {
        $right = $value instanceof SqlElement ? $value : BindParameter::of($value, $this->getType());
        return new BinaryExpression($this, $operator, $right);
    }
}
