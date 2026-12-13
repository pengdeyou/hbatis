<?php

declare(strict_types=1);

namespace Hbatis\Types;

use Hbatis\Dialect\Dialect;

/** 浮点数（FLOAT）。 */
class FloatType extends AbstractType
{
    public function getName(): string
    {
        return 'FLOAT';
    }

    public function getPhpType(): string
    {
        return 'float';
    }

    public function getSqlType(Dialect $dialect): string
    {
        return 'FLOAT';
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
