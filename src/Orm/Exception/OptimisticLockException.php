<?php

declare(strict_types=1);

namespace Hbatis\Orm\Exception;

/** 乐观锁冲突：数据已被其他事务修改。 */
class OptimisticLockException extends HbatisException
{
    public static function conflict(string $entityClass, mixed $id): self
    {
        $suffix = is_scalar($id) ? (string) $id : json_encode($id, JSON_UNESCAPED_UNICODE);
        return new self('乐观锁冲突：' . $entityClass . ' #' . $suffix . ' 已被其他事务修改');
    }
}
