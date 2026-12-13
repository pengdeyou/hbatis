<?php

declare(strict_types=1);

namespace Hbatis\Dialect;

use Hbatis\Types\Type;

/** PostgreSQL 方言。 */
class PostgreSqlDialect extends Dialect
{
    public function getName(): string
    {
        return 'postgresql';
    }

    public function quoteIdentifier(string $name): string
    {
        return '"' . str_replace('"', '""', $name) . '"';
    }

    public function getAutoIncrementClause(): string
    {
        return '';
    }

    public function supportsReturning(): bool
    {
        return true;
    }

    public function supportsUpsert(): bool
    {
        return true;
    }

    public function supportsUpdateFrom(): bool
    {
        return true;
    }

    public function renderVarchar(int $length): string
    {
        return 'VARCHAR(' . $length . ')';
    }

    public function renderJsonType(): string
    {
        return 'JSONB';
    }

    public function renderBooleanType(): string
    {
        return 'BOOLEAN';
    }

    public function renderBinaryType(): string
    {
        return 'BYTEA';
    }

    public function renderArrayType(Type $element): string
    {
        return $element->getSqlType($this) . '[]';
    }

    /** BIGSERIAL：PostgreSQL 的 SERIAL 是类型本身。 */
    public function renderAutoIncrementType(string $baseType): string
    {
        return str_contains($baseType, 'BIGINT') ? 'BIGSERIAL' : 'SERIAL';
    }
}
