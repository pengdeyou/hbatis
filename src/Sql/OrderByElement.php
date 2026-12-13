<?php

declare(strict_types=1);

namespace Hbatis\Sql;

/** 排序项。 */
class OrderByElement
{
    public function __construct(
        public readonly SqlElement $expression,
        public readonly bool $ascending = true,
    ) {
    }
}
