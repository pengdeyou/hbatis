<?php

declare(strict_types=1);

namespace Hbatis\Sql;

/**
 * 窗口定义（{@code OVER (...)} 子句）。
 *
 * <pre>{@code
 * $window = Window::of()
 *     ->partition_by($users->c->dept_id)
 *     ->order_by($users->c->salary->desc())
 *     ->frame('ROWS BETWEEN UNBOUNDED PRECEDING AND CURRENT ROW');
 *
 * $users->c->salary->sum()->over($window);
 * }</pre>
 */
class Window implements SqlElement
{
    /** @var SqlElement[] PARTITION BY 表达式 */
    private array $partitionBy = [];

    /** @var OrderByElement[] ORDER BY 表达式 */
    private array $orderBy = [];

    private ?string $frame = null;

    public static function of(): self
    {
        return new self();
    }

    /** PARTITION BY。 */
    public function partition_by(SqlElement ...$expressions): self
    {
        $copy = clone $this;
        foreach ($expressions as $expression) {
            $copy->partitionBy[] = $expression;
        }
        return $copy;
    }

    /** ORDER BY（窗口内排序）。 */
    public function order_by(OrderByElement|SqlElement ...$expressions): self
    {
        $copy = clone $this;
        foreach ($expressions as $expression) {
            $copy->orderBy[] = $expression instanceof OrderByElement
                ? $expression
                : new OrderByElement($expression, true);
        }
        return $copy;
    }

    /**
     * 窗口帧。
     *
     * <p>如 {@code ROWS BETWEEN UNBOUNDED PRECEDING AND CURRENT ROW}、
     * {@code RANGE BETWEEN 1 PRECEDING AND 1 FOLLOWING}。</p>
     */
    public function frame(string $frame): self
    {
        $copy = clone $this;
        $copy->frame = $frame;
        return $copy;
    }

    /** @return SqlElement[] */
    public function getPartitionBy(): array
    {
        return $this->partitionBy;
    }

    /** @return OrderByElement[] */
    public function getOrderBy(): array
    {
        return $this->orderBy;
    }

    public function getFrame(): ?string
    {
        return $this->frame;
    }

    /** 是否为空窗口（{@code OVER ()}）。 */
    public function isEmpty(): bool
    {
        return $this->partitionBy === [] && $this->orderBy === [] && $this->frame === null;
    }
}
