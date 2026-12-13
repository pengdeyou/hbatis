<?php

declare(strict_types=1);

namespace Hbatis\Orm;

use Hbatis\Engine;

/**
 * 会话工厂构造器。
 *
 * <p>PHP 不支持嵌套类声明，构造器单独成类。</p>
 */
final class SessionFactoryBuilder
{
    private ?Engine $engine = null;
    private ?MetadataRegistry $registry = null;

    /** @var \Hbatis\Orm\Interceptor\SessionInterceptor[] */
    private array $interceptors = [];

    public function engine(Engine $engine): self
    {
        $this->engine = $engine;
        return $this;
    }

    public function registry(MetadataRegistry $registry): self
    {
        $this->registry = $registry;
        return $this;
    }

    /** 注册拦截器（可多次调用）。 */
    public function interceptor(Interceptor\SessionInterceptor ...$interceptors): self
    {
        foreach ($interceptors as $interceptor) {
            $this->interceptors[] = $interceptor;
        }
        return $this;
    }

    public function build(): SessionFactory
    {
        if ($this->engine === null) {
            throw Exception\HbatisException::argumentError('必须提供 Engine');
        }
        return new SessionFactory(
            $this->engine,
            $this->registry ?? Model::registry(),
            $this->interceptors
        );
    }
}
