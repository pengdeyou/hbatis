<?php

declare(strict_types=1);

namespace Hbatis\Orm;

use Hbatis\Orm\Exception\HbatisException;
use Hbatis\Orm\Tenant\TenantContext;
use Hbatis\Schema\Table;
use Hbatis\Sql\Insert;
use Hbatis\Sql\Update;

/**
 * 批量持久化：把多条记录合并成少量 SQL 执行。
 *
 * <p>对应 PyBatis 的 {@code bulk_insert_mappings} / {@code bulk_update_mappings}。</p>
 *
 * <p><b>批量插入</b>按「列集合」分组后拼成一条多值 INSERT：</p>
 * <pre>{@code
 * INSERT INTO "users" ("name", "email") VALUES (?, ?), (?, ?)
 * }</pre>
 *
 * <p><b>批量更新</b>按「被更新的列集合」分组，用 CASE WHEN 把多行的不同值合并成
 * 一条 UPDATE（单列主键时）：</p>
 * <pre>{@code
 * UPDATE "users"
 *    SET "name" = CASE WHEN "id" = ? THEN ? WHEN "id" = ? THEN ? END
 *  WHERE "id" IN (?, ?)
 * }</pre>
 *
 * <p>复合主键无法用 {@code IN} 定位，改为逐行更新。</p>
 *
 * <p>全部只用绑定参数，不做字符串拼接。</p>
 */
final class BulkOperation
{
    /** 单条语句允许的最大绑定参数数（超出则拆批）。 */
    public const MAX_PARAMS = 900;

    public function __construct(private Session $session)
    {
    }

    // ---------- 批量插入 ----------

    /**
     * 批量插入（多值 INSERT）。
     *
     * <p>每项是「属性名 => 值」的关联数组，属性名对应实体属性或数据库列名。
     * 行按列集合分组：列集合不同的行无法合并成一条 INSERT，会拆成多条。</p>
     *
     * <pre>{@code
     * $session->bulk_insert(User::class, [
     *     ['name' => '张三', 'email' => 'a@example.com'],
     *     ['name' => '李四', 'email' => 'b@example.com'],
     * ]);
     * }</pre>
     *
     * @param class-string $entityClass 实体类
     * @param array<int, array<string, mixed>> $rows 待插入的行
     * @return int 受影响行数
     */
    public function insert(string $entityClass, array $rows): int
    {
        if ($rows === []) {
            return 0;
        }
        $metadata = $this->session->getRegistry()->metadata_for($entityClass);
        $table = $this->session->table_of($metadata);

        // 按列集合分组：不同列集合的行无法合并为一条多值 INSERT
        $groups = [];
        foreach ($rows as $index => $row) {
            if (!is_array($row)) {
                throw HbatisException::argumentError(
                    '批量插入的每一项必须是关联数组，第 ' . $index . ' 项不是');
            }
            $values = $this->resolve_insert_values($metadata, $row);
            $groups[implode(',', array_keys($values))][] = $values;
        }

        $affected = 0;
        foreach ($groups as $group) {
            $columns = count($group[0] ?? []);
            foreach (array_chunk($group, $this->chunk_size($columns)) as $chunk) {
                $affected += $this->execute_insert($table, $chunk)->rowCount();
            }
        }
        return $affected;
    }

    /**
     * 批量插入并回填自增主键。
     *
     * <p>优先用方言的 {@code INSERT ... RETURNING}（PostgreSQL / SQLite / Oracle）精确
     * 取回全部新主键；MySQL 不支持 RETURNING，只能取首个自增值并按自增顺序推算
     * （实测 {@code lastInsertId()} 返回本次多值插入的<strong>首个</strong>自增值）。</p>
     *
     * @param class-string $entityClass 实体类
     * @param array<int, array<string, mixed>> $rows 待插入的行
     * @return array<int, mixed> 与入参同序的新生成主键（无法取回时为空数组）
     */
    public function insert_with_ids(string $entityClass, array $rows): array
    {
        if ($rows === []) {
            return [];
        }
        $metadata = $this->session->getRegistry()->metadata_for($entityClass);
        $table = $this->session->table_of($metadata);
        $primaryKey = $metadata->getSinglePrimaryKey();
        if ($primaryKey === null || !$primaryKey->autoincrement) {
            throw HbatisException::mappingError(
                '只有单列自增主键的实体才能批量回填主键：' . $entityClass);
        }

        // 按列集合分组（显式给主键的行与数据库生成主键的行自然分开）
        $groups = [];
        foreach ($rows as $index => $row) {
            if (!is_array($row)) {
                throw HbatisException::argumentError(
                    '批量插入的每一项必须是关联数组，第 ' . $index . ' 项不是');
            }
            $values = $this->resolve_insert_values($metadata, $row);
            $groups[implode(',', array_keys($values))][] = [$index, $values];
        }

        $ids = [];
        foreach ($groups as $group) {
            $columns = count($group[0][1] ?? []);
            // 每组要么全部显式给主键、要么全部由数据库生成
            $explicit = array_key_exists($primaryKey->column, $group[0][1]);
            foreach (array_chunk($group, $this->chunk_size($columns)) as $chunk) {
                if ($explicit) {
                    foreach ($chunk as [$index, $values]) {
                        $ids[$index] = $values[$primaryKey->column];
                    }
                    continue;
                }
                $result = $this->execute_insert($table, array_column($chunk, 1), $primaryKey);
                $generated = $this->read_generated_ids($result, $primaryKey->column, count($chunk));
                foreach ($chunk as $offset => [$index, $_]) {
                    $ids[$index] = $generated[$offset] ?? null;
                }
            }
        }
        ksort($ids);
        return array_values($ids);
    }

    // ---------- 批量更新 ----------

    /**
     * 批量更新（按主键定位，多行合并为一条 CASE WHEN UPDATE）。
     *
     * <p>每项是「属性名 => 值」的关联数组，<b>必须包含全部主键属性</b>；
     * 其余属性为被更新的列。行按「被更新的列集合」分组：列集合不同则拆成多条。</p>
     *
     * <pre>{@code
     * $session->bulk_update(User::class, [
     *     ['id' => 1, 'name' => '王五'],
     *     ['id' => 2, 'name' => '赵六'],
     * ]);
     * }</pre>
     *
     * @param class-string $entityClass 实体类
     * @param array<int, array<string, mixed>> $rows 待更新的行（须含主键）
     * @return int 受影响行数
     */
    public function update(string $entityClass, array $rows): int
    {
        if ($rows === []) {
            return 0;
        }
        $metadata = $this->session->getRegistry()->metadata_for($entityClass);
        $table = $this->session->table_of($metadata);
        $primaryKeys = $metadata->getPrimaryKeyColumns();
        if ($primaryKeys === []) {
            throw HbatisException::mappingError('实体没有主键，无法批量更新：' . $entityClass);
        }

        // 按「被更新的列集合」分组
        $groups = [];
        foreach ($rows as $index => $row) {
            if (!is_array($row)) {
                throw HbatisException::argumentError(
                    '批量更新的每一项必须是关联数组，第 ' . $index . ' 项不是');
            }
            [$keys, $setValues] = $this->resolve_update_values($metadata, $row, $primaryKeys);
            $groups[implode(',', array_keys($setValues))][] = [$keys, $setValues];
        }

        $affected = 0;
        foreach ($groups as $group) {
            $columns = count($group[0][1] ?? []);
            // 每行消耗 2 个参数（WHEN 条件 + THEN 值），IN 列表再消耗 1 个
            foreach (array_chunk($group, $this->chunk_size($columns * 2 + 1)) as $chunk) {
                $affected += $this->execute_update($metadata, $table, $primaryKeys, $chunk);
            }
        }
        return $affected;
    }

    // ---------- 内部 ----------

    /**
     * 解析插入值：属性名 → 数据库列名，并补齐托管列（租户 / 版本 / 审计 / 鉴别器）。
     *
     * @return array<string, mixed> 列名 => 值
     */
    private function resolve_insert_values(EntityMetadata $metadata, array $row): array
    {
        $values = [];
        foreach ($row as $property => $value) {
            $column = $metadata->findColumn((string) $property);
            if ($column === null) {
                throw HbatisException::mappingError(
                    '实体 ' . $metadata->entityClass . ' 没有列 ' . $property);
            }
            // 自增主键未显式给值时不写入，交给数据库生成
            if ($column->autoincrement && $value === null) {
                continue;
            }
            $values[$column->column] = $value === null ? null : $column->type->convert($value);
        }

        // 托管列补默认值
        if ($metadata->tenantColumn !== null
            && !array_key_exists($metadata->tenantColumn->column, $values)
            && TenantContext::get() !== null) {
            $values[$metadata->tenantColumn->column] = $metadata->tenantColumn->type
                ->convert(TenantContext::get());
        }
        if ($metadata->versionColumn !== null && !array_key_exists($metadata->versionColumn->column, $values)) {
            $values[$metadata->versionColumn->column] = $metadata->versionColumn->type
                ->convert($metadata->versionInitial);
        }
        $now = new \DateTimeImmutable();
        foreach ([$metadata->createdAtColumn, $metadata->updatedAtColumn] as $audit) {
            if ($audit !== null && !array_key_exists($audit->column, $values)) {
                $values[$audit->column] = $audit->type->convert($now->format('Y-m-d H:i:s'));
            }
        }
        // SINGLE_TABLE 继承：写入鉴别器值
        if ($metadata->discriminatorColumn !== null
            && $metadata->discriminatorValue !== null
            && !array_key_exists($metadata->discriminatorColumn->column, $values)) {
            $values[$metadata->discriminatorColumn->column] = $metadata->discriminatorValue;
        }
        return $values;
    }

    /**
     * 解析更新值：拆出主键值与待更新列。
     *
     * @param ColumnMetadata[] $primaryKeys 主键列
     * @return array{0: array<string, mixed>, 1: array<string, mixed>} [主键值, 待更新列]
     */
    private function resolve_update_values(
        EntityMetadata $metadata,
        array $row,
        array $primaryKeys
    ): array {
        $keys = [];
        $setValues = [];
        $primaryKeyNames = [];
        foreach ($primaryKeys as $primaryKey) {
            $primaryKeyNames[$primaryKey->column] = $primaryKey;
        }

        foreach ($row as $property => $value) {
            $column = $metadata->findColumn((string) $property);
            if ($column === null) {
                throw HbatisException::mappingError(
                    '实体 ' . $metadata->entityClass . ' 没有列 ' . $property);
            }
            if (isset($primaryKeyNames[$column->column])) {
                $keys[$column->column] = $value === null ? null : $column->type->convert($value);
                continue;
            }
            // 逻辑删除标记列不在批量更新中直接改写
            if ($metadata->softDeleteColumn !== null
                && $metadata->softDeleteColumn->column === $column->column) {
                continue;
            }
            $setValues[$column->column] = $value === null ? null : $column->type->convert($value);
        }

        foreach ($primaryKeyNames as $columnName => $primaryKey) {
            if (!array_key_exists($columnName, $keys) || $keys[$columnName] === null) {
                throw HbatisException::mappingError(
                    '批量更新的行缺少主键值：' . $metadata->entityClass . '.' . $primaryKey->property);
            }
        }
        if ($setValues === []) {
            throw HbatisException::argumentError('批量更新的行没有可更新的列');
        }
        return [$keys, $setValues];
    }

    /**
     * 执行一条多值 INSERT。
     *
     * @param array<int, array<string, mixed>> $chunk 同一列集合的一组行
     * @param ColumnMetadata|null $primaryKey 需要回填主键时传入
     * @return \Hbatis\Result 执行结果（带回填主键时结果行内含主键列）
     */
    private function execute_insert(
        Table $table,
        array $chunk,
        ?ColumnMetadata $primaryKey = null
    ): \Hbatis\Result {
        if ($chunk === []) {
            return new \Hbatis\Result();
        }
        $insert = new Insert($table);
        foreach ($chunk as $row) {
            $insert->values($row);
        }
        $useReturning = $primaryKey !== null
            && $this->session->getEngine()->getDialect()->supportsBulkReturning();
        if ($useReturning) {
            $insert->returning($table->c->{$primaryKey->column});
        }
        return $this->session->connection()->execute($insert);
    }

    /**
     * 读取一批新生成的主键。
     *
     * <p>{@code RETURNING} 可用时直接读结果行；不可用时退化为 {@code lastInsertId()}。
     * 各库语义不同（实测）：MySQL 返回本次多值插入的<strong>首个</strong>自增值，
     * SQLite / PostgreSQL 返回<strong>末个</strong>，据此反推整批。</p>
     *
     * @return array<int, mixed> 主键列表
     */
    private function read_generated_ids(
        \Hbatis\Result $result,
        string $column,
        int $count
    ): array {
        // RETURNING 路径：结果行内含主键列
        $ids = [];
        foreach ($result->all() as $row) {
            if (array_key_exists($column, $row)) {
                $ids[] = $row[$column];
            }
        }
        if (count($ids) === $count) {
            return $ids;
        }

        $last = $result->lastInsertId();
        if ($last === null) {
            return [];
        }
        $base = (int) $last;
        // 无 RETURNING 时：MySQL 给首个自增值（偏移 0），SQLite / PG 给末个（偏移 count-1）
        $offset = $this->session->getEngine()->getDialect()->supportsBulkReturning()
            ? $count - 1
            : 0;
        $ids = [];
        for ($i = 0; $i < $count; $i++) {
            $ids[] = $base - $offset + $i;
        }
        return $ids;
    }

    /**
     * 执行一条 CASE WHEN 批量更新（单列主键时合并为一条语句）。
     *
     * @param ColumnMetadata[] $primaryKeys 主键列
     * @param array<int, array{0: array<string, mixed>, 1: array<string, mixed>}> $chunk
     */
    private function execute_update(
        EntityMetadata $metadata,
        Table $table,
        array $primaryKeys,
        array $chunk
    ): int {
        if ($chunk === []) {
            return 0;
        }
        $connection = $this->session->connection();
        $singleKey = count($primaryKeys) === 1 ? $primaryKeys[0] : null;

        if ($singleKey === null) {
            // 复合主键无法用 IN 定位，逐行更新
            $affected = 0;
            foreach ($chunk as [$keys, $setValues]) {
                $update = new Update($table);
                foreach ($setValues as $columnName => $value) {
                    $update->set($columnName, $value);
                }
                foreach ($primaryKeys as $primaryKey) {
                    $update->where($table->c->{$primaryKey->column}->eq($keys[$primaryKey->column]));
                }
                $affected += $this->apply_tenant($connection, $metadata, $table, $update);
            }
            return $affected;
        }

        // 单列主键：一条 CASE WHEN UPDATE 覆盖整批
        $update = new Update($table);
        foreach ($chunk[0][1] as $columnName => $_) {
            $cases = [];
            foreach ($chunk as [$keys, $setValues]) {
                $cases[] = [
                    $table->c->{$singleKey->column}->eq($keys[$singleKey->column]),
                    $setValues[$columnName],
                ];
            }
            $update->set_case($columnName, $cases);
        }
        $keyValues = [];
        foreach ($chunk as [$keys, $_]) {
            $keyValues[] = $keys[$singleKey->column];
        }
        $update->where($table->c->{$singleKey->column}->in($keyValues));
        return $this->apply_tenant($connection, $metadata, $table, $update);
    }

    /**
     * 附加租户条件并执行。
     */
    private function apply_tenant(
        \Hbatis\Connection $connection,
        EntityMetadata $metadata,
        Table $table,
        Update $update
    ): int {
        $tenant = $this->session->tenant_condition($metadata, $table);
        if ($tenant !== null) {
            $update->where($tenant);
        }
        return $connection->execute($update)->rowCount();
    }

    /**
     * 每条语句放多少行（受绑定参数上限约束）。
     *
     * @param int $paramsPerRow 每行消耗的绑定参数数
     */
    private function chunk_size(int $paramsPerRow): int
    {
        if ($paramsPerRow <= 0) {
            return 1;
        }
        return max(1, intdiv(self::MAX_PARAMS, $paramsPerRow));
    }
}
