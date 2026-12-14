<?php

declare(strict_types=1);

namespace Hbatis\Dialect;

use Hbatis\Types\Type;

/** Oracle 方言。 */
class OracleDialect extends Dialect
{
    public function getName(): string
    {
        return 'oracle';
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

    public function supportsBulkReturning(): bool
    {
        return true;
    }

    public function renderVarchar(int $length): string
    {
        return 'VARCHAR2(' . $length . ')';
    }

    public function renderTextType(): string
    {
        return 'CLOB';
    }

    public function renderJsonType(): string
    {
        return 'CLOB';
    }

    public function renderBooleanType(): string
    {
        return 'NUMBER(1)';
    }

    public function renderBinaryType(): string
    {
        return 'BLOB';
    }

    public function renderArrayType(Type $element): string
    {
        return $this->renderTextType();
    }

    /** Oracle 分页使用 OFFSET ... FETCH NEXT。 */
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

    public function renderDropIndex(string $tableName, string $indexName): string
    {
        return 'DROP INDEX ' . $this->quoteIdentifier($indexName);
    }
}
