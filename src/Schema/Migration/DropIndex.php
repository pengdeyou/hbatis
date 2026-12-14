<?php

declare(strict_types=1);

namespace Hbatis\Schema\Migration;

use Hbatis\Dialect\Dialect;

/** 删除索引（非破坏性：不影响数据）。 */
final class DropIndex extends Change
{
    public function __construct(
        public readonly string $index,
    ) {
    }

    public function isDestructive(): bool
    {
        return false;
    }

    public function toSql(Dialect $dialect): array
    {
        return [$dialect->renderDropIndex($this->index)];
    }
}
