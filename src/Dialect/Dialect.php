<?php

declare(strict_types=1);

namespace Hbatis\Dialect;

use Hbatis\Types\Type;

/**
 * 方言：负责标识符引号、DDL 类型渲染、分页语法等数据库差异。
 *
 * <p>对应 PyBatis 的 dialects 模块。</p>
 */
abstract class Dialect
{
    /** 方言名。 */
    abstract public function getName(): string;

    /** 标识符加引号。 */
    abstract public function quoteIdentifier(string $name): string;

    /** 自增列追加的关键字。 */
    public function getAutoIncrementClause(): string
    {
        return 'AUTO_INCREMENT';
    }

    /** 是否把单列自增主键内联到列定义。 */
    public function supportsInlinePrimaryKey(): bool
    {
        return false;
    }

    /** 是否支持 RETURNING。 */
    public function supportsReturning(): bool
    {
        return false;
    }

    /** 是否支持 UPSERT。 */
    public function supportsUpsert(): bool
    {
        return false;
    }

    /** 是否支持 UPDATE ... FROM（PG / SQLite）。 */
    public function supportsUpdateFrom(): bool
    {
        return false;
    }

    /** 渲染 VARCHAR。 */
    public function renderVarchar(int $length): string
    {
        return 'VARCHAR(' . $length . ')';
    }

    /** 渲染长文本。 */
    public function renderTextType(): string
    {
        return 'TEXT';
    }

    /** 渲染定点小数。 */
    public function renderNumeric(int $precision, int $scale): string
    {
        return 'NUMERIC(' . $precision . ', ' . $scale . ')';
    }

    /** 渲染布尔。 */
    public function renderBooleanType(): string
    {
        return 'BOOLEAN';
    }

    /** 渲染 JSON。 */
    public function renderJsonType(): string
    {
        return 'TEXT';
    }

    /** 渲染二进制大对象。 */
    public function renderBinaryType(): string
    {
        return 'BLOB';
    }

    /** 渲染时间戳。 */
    public function renderTimestampType(): string
    {
        return 'TIMESTAMP';
    }

    /** 渲染数组列类型。 */
    public function renderArrayType(Type $element): string
    {
        return $this->renderTextType();
    }

    /**
     * 分页子句。
     *
     * @param int|null $limit  条数
     * @param int|null $offset 偏移
     */
    public function getLimitClause(?int $limit, ?int $offset): string
    {
        if ($limit === null && $offset === null) {
            return '';
        }
        $sql = ' LIMIT ' . ($limit ?? -1);
        if ($offset !== null && $offset > 0) {
            $sql .= ' OFFSET ' . $offset;
        }
        return $sql;
    }

    /** 删除索引语句。 */
    public function renderDropIndex(string $tableName, string $indexName): string
    {
        return 'DROP INDEX IF EXISTS ' . $this->quoteIdentifier($indexName);
    }
}
