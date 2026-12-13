<?php

declare(strict_types=1);

namespace Hbatis\Types;

/** 双精度浮点（DOUBLE）。 */
class DoubleType extends AbstractType
{
    public function getName(): string
    {
        return 'DOUBLE';
    }

    public function getPhpType(): string
    {
        return 'float';
    }

    public function convert(mixed $value): mixed
    {
        return $value === null ? null : (float) $value;
    }

    public function fetch(mixed $value): mixed
    {
        return $value === null ? null : (float) $value;
    }
}
