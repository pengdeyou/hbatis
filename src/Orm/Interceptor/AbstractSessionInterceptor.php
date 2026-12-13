<?php

declare(strict_types=1);

namespace Hbatis\Orm\Interceptor;

use Hbatis\Orm\Session;
use Hbatis\Result;
use Hbatis\Sql\SqlElement;

/** 空实现的拦截器基类，只覆写关心的钩子。 */
abstract class AbstractSessionInterceptor implements SessionInterceptor
{
    public function before_insert(Session $session, object $entity): void
    {
    }

    public function after_insert(Session $session, object $entity): void
    {
    }

    public function before_update(Session $session, object $entity): void
    {
    }

    public function after_update(Session $session, object $entity): void
    {
    }

    public function before_delete(Session $session, object $entity): void
    {
    }

    public function after_delete(Session $session, object $entity): void
    {
    }

    public function before_query(Session $session, string $entityClass, SqlElement $statement): void
    {
    }

    public function after_query(Session $session, string $entityClass, Result $result): void
    {
    }
}
