<?php

declare(strict_types=1);

namespace Hbatis;

use Hbatis\Dialect\Dialect;
use Hbatis\Dialect\MssqlDialect;
use Hbatis\Dialect\MySqlDialect;
use Hbatis\Dialect\OracleDialect;
use Hbatis\Dialect\PostgreSqlDialect;
use Hbatis\Dialect\SqliteDialect;
use Hbatis\Orm\Exception\HbatisException;
use Hbatis\Sql\CompiledStatement;
use Hbatis\Sql\Compiler\SqlCompiler;
use Hbatis\Sql\SqlElement;

/**
 * 引擎：连接池 + 方言 + 编译器。
 *
 * <p>对应 PyBatis 的 {@code create_engine()}。</p>
 *
 * <pre>{@code
 * $engine = create_engine('sqlite:///:memory:');
 * $engine = create_engine('mysql://user:pass@localhost:3306/mydb?charset=utf8mb4');
 * }</pre>
 */
class Engine
{
    /** @var \PDO[] 连接池 */
    private array $pool = [];

    private int $cursor = 0;
    private bool $echo;
    private Dialect $dialect;
    private SqlCompiler $compiler;
    private string $url;
    private array $options;

    public function __construct(string $url, array $options = [])
    {
        $this->url = $url;
        $this->options = $options;
        $this->echo = (bool) ($options['echo'] ?? false);
        $this->dialect = $this->resolve_dialect($url, $options['dialect'] ?? null);
        $this->compiler = new SqlCompiler($this->dialect);
    }

    /** 便捷构造。 */
    public static function create(string $url, array $options = []): self
    {
        return new self($url, $options);
    }

    public function getDialect(): Dialect
    {
        return $this->dialect;
    }

    public function getCompiler(): SqlCompiler
    {
        return $this->compiler;
    }

    public function getUrl(): string
    {
        return $this->url;
    }

    /** 是否打印 SQL。 */
    public function echo(bool $echo = true): self
    {
        $this->echo = $echo;
        return $this;
    }

    public function isEcho(): bool
    {
        return $this->echo;
    }

    /** 取出连接。 */
    public function connect(): Connection
    {
        return new Connection($this, $this->checkout());
    }

    /**
     * 事务上下文：回调内自动提交，异常自动回滚。
     *
     * <pre>{@code
     * $engine->begin(function (Connection $conn) {
     *     $conn->execute(insert($users)->values(['name' => '张三']));
     * });
     * }</pre>
     */
    public function begin(callable $work): mixed
    {
        $connection = $this->connect();
        try {
            $connection->begin();
            $result = $work($connection);
            $connection->commit();
            return $result;
        } catch (\Throwable $e) {
            $connection->rollback();
            throw $e;
        } finally {
            $connection->close();
        }
    }

    /** 执行一条语句（自动提交）。 */
    public function execute(SqlElement $statement): Result
    {
        $connection = $this->connect();
        try {
            return $connection->execute($statement);
        } finally {
            $connection->close();
        }
    }

    /** 释放所有连接。 */
    public function dispose(): void
    {
        foreach ($this->pool as $pdo) {
            $pdo = null;
        }
        $this->pool = [];
    }

    // ---------- 内部 ----------

    /** 借用连接（简单池：按池大小轮转）。 */
    private function checkout(): \PDO
    {
        if ($this->pool !== []) {
            $index = $this->cursor % count($this->pool);
            $this->cursor++;
            return $this->pool[$index];
        }
        $pdo = $this->create_pdo();
        $poolSize = max(1, (int) ($this->options['pool_size'] ?? 1));
        if (count($this->pool) < $poolSize) {
            $this->pool[] = $pdo;
        }
        return $pdo;
    }

    /** 建立 PDO 连接。 */
    private function create_pdo(): \PDO
    {
        $parsed = $this->parse_url($this->url);
        $options = [
            \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
            \PDO::ATTR_DEFAULT_FETCH_MODE => \PDO::FETCH_ASSOC,
            \PDO::ATTR_EMULATE_PREPARES => false,
        ];
        if (isset($this->options['options']) && is_array($this->options['options'])) {
            $options = $options + $this->options['options'];
        }
        try {
            $pdo = new \PDO($parsed['dsn'], $parsed['username'], $parsed['password'], $options);
        } catch (\PDOException $e) {
            throw HbatisException::databaseError('连接数据库失败：' . $this->url, $e);
        }
        return $pdo;
    }

    /** 解析 URL → DSN 与账号。 */
    private function parse_url(string $url): array
    {
        $scheme = $this->extract_scheme($url);
        $driver = str_contains($scheme, '+') ? explode('+', $scheme)[0] : $scheme;

        if ($driver === 'sqlite') {
            // sqlite:///:memory: 与 sqlite:///path/to.db 都不是标准 URL，单独解析
            $path = substr($url, strlen('sqlite://'));
            $path = $path === '' ? ':memory:' : $path;
            $dsn = ($path === ':memory:' || $path === '/:memory:')
                ? 'sqlite::memory:'
                : 'sqlite:' . $path;
            return ['dsn' => $dsn, 'username' => null, 'password' => null];
        }

        $parts = parse_url($url);
        if ($parts === false || !isset($parts['scheme'])) {
            throw HbatisException::argumentError('无法解析数据库 URL：' . $url);
        }
        $host = $parts['host'] ?? '127.0.0.1';
        $port = $parts['port'] ?? null;
        $database = isset($parts['path']) ? ltrim($parts['path'], '/') : '';
        $username = isset($parts['user']) ? urldecode($parts['user']) : null;
        $password = isset($parts['pass']) ? urldecode($parts['pass']) : null;
        $query = [];
        if (isset($parts['query'])) {
            parse_str($parts['query'], $query);
        }

        $dsn = match ($driver) {
            'mysql', 'mariadb' => $this->build_dsn('mysql', [
                'host' => $host,
                'port' => $port,
                'dbname' => $database,
                'charset' => $query['charset'] ?? 'utf8mb4',
            ]),
            'postgres', 'postgresql', 'pgsql' => $this->build_dsn('pgsql', [
                'host' => $host,
                'port' => $port,
                'dbname' => $database,
            ]),
            'oracle' => $this->build_dsn('oci', [
                'dbname' => $database === '' ? '//' . $host . '/XE' : $database,
            ]),
            'mssql', 'sqlsrv' => $this->build_dsn('sqlsrv', [
                'host' => $host,
                'port' => $port,
                'dbname' => $database,
            ]),
            default => throw HbatisException::noSuchDialect($driver),
        };
        return ['dsn' => $dsn, 'username' => $username, 'password' => $password];
    }

    /** 从 URL 中取出协议名。 */
    private function extract_scheme(string $url): string
    {
        if (!preg_match('#^([a-zA-Z0-9+]+)://#', $url, $matches)) {
            throw HbatisException::argumentError('无法解析数据库 URL：' . $url);
        }
        return strtolower($matches[1]);
    }

    /** @param array<string, mixed> $parts */
    private function build_dsn(string $prefix, array $parts): string
    {
        $segments = [];
        foreach ($parts as $key => $value) {
            if ($value === null || $value === '') {
                continue;
            }
            $segments[] = $key . '=' . $value;
        }
        return $prefix . ':' . implode(';', $segments);
    }

    /** 由 URL 或显式配置确定方言。 */
    private function resolve_dialect(string $url, ?string $configured): Dialect
    {
        if ($configured !== null && $configured !== '') {
            return $this->dialect_by_name($configured);
        }
        $scheme = $this->extract_scheme($url);
        $driver = str_contains($scheme, '+') ? explode('+', $scheme)[0] : $scheme;
        return $this->dialect_by_name(match ($driver) {
            'sqlite' => 'sqlite',
            'mysql', 'mariadb' => 'mysql',
            'postgres', 'postgresql', 'pgsql' => 'postgresql',
            'oracle' => 'oracle',
            'mssql', 'sqlsrv' => 'mssql',
            default => throw HbatisException::noSuchDialect($driver),
        });
    }

    private function dialect_by_name(string $name): Dialect
    {
        return match (strtolower($name)) {
            'sqlite' => new SqliteDialect(),
            'mysql', 'mariadb' => new MySqlDialect(),
            'postgresql', 'postgres', 'pgsql' => new PostgreSqlDialect(),
            'oracle' => new OracleDialect(),
            'mssql', 'sqlsrv' => new MssqlDialect(),
            default => throw HbatisException::noSuchDialect($name),
        };
    }
}
