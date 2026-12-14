<?php

declare(strict_types=1);

namespace Hbatis\Dialect;

use Hbatis\Types\Type;

/** SQLite 方言。 */
class SqliteDialect extends Dialect
{
    public function getName(): string
    {
        return 'sqlite';
    }

    public function quoteIdentifier(string $name): string
    {
        return '"' . str_replace('"', '""', $name) . '"';
    }

    public function supportsReturning(): bool
    {
        return true;
    }

    public function supportsBulkReturning(): bool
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

    public function renderJsonType(): string
    {
        return 'TEXT';
    }

    public function renderBooleanType(): string
    {
        return 'BOOLEAN';
    }

    public function renderBinaryType(): string
    {
        return 'BLOB';
    }

    public function supportsInlinePrimaryKey(): bool
    {
        // SQLite 只有 INTEGER PRIMARY KEY 才是 rowid 别名（自增）
        return true;
    }

    public function renderAutoIncrementType(): string
    {
        return 'INTEGER';
    }

    public function renderArrayType(Type $element): string
    {
        return 'TEXT';
    }

    /** SQLite 没有存储过程，只有自定义函数。 */
    public function supportsProcedureCall(): bool
    {
        return false;
    }

    /** SQLite 用 sqlite_master 判断表是否存在。 */
    public function tableExistsSql(): string
    {
        return "SELECT COUNT(*) FROM sqlite_master WHERE type = 'table' AND name = ?";
    }

    /** SQLite 用 sqlite_master 判断索引是否存在。 */
    public function indexExistsSql(): string
    {
        return "SELECT COUNT(*) FROM sqlite_master WHERE type = 'index' AND name = ?";
    }
}
