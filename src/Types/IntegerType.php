<?php

declare(strict_types=1);

namespace Hbatis\Types;

/** 整数（INT）。 */
class IntegerType extends AbstractType
{
    public function getName(): string
    {
        return 'INTEGER';
    }

    public function getPhpType(): string
    {
        return 'int';
    }

    public function convert(mixed $value): mixed
    {
        return $value === null ? null : (int) $value;
    }

    public function fetch(mixed $value): mixed
    {
        return $value === null ? null : (int) $value;
    }
}
