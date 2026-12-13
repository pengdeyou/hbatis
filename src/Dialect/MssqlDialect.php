<?php

declare(strict_types=1);

namespace Hbatis\Dialect;

use Hbatis\Types\Type;

/** Microsoft SQL Server 方言。 */
class MssqlDialect extends Dialect
{
    public function getName(): string
    {
        return 'mssql';
    }

    public function quoteIdentifier(string $name): string
    {
        return '[' . str_replace(']', ']]', $name) . ']';
    }

    public function getAutoIncrementClause(): string
    {
        return 'IDENTITY';
    }

    public function renderVarchar(int $length): string
    {
        return 'NVARCHAR(' . $length . ')';
    }

    public function renderTextType(): string
    {
        return 'NVARCHAR(MAX)';
    }

    public function renderJsonType(): string
    {
        return 'NVARCHAR(MAX)';
    }

    public function renderBooleanType(): string
    {
        return 'BIT';
    }

    public function renderBinaryType(): string
    {
        return 'VARBINARY(MAX)';
    }

    public function renderArrayType(Type $element): string
    {
        return 'NVARCHAR(MAX)';
    }

    /** SQL Server 分页：OFFSET ... FETCH NEXT（必须带 ORDER BY）。 */
    public function getLimitClause(?int $limit, ?int $offset): string
    {
        if ($limit === null && $offset === null) {
            return '';
        }
        $sql = ' OFFSET ' . ($offset ?? 0) . ' ROWS';
        if ($limit !== null) {
            $sql .= ' FETCH NEXT ' . $limit . ' ROWS ONLY';
        }
        return $sql;
    }
}
