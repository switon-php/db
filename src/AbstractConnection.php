<?php

declare(strict_types=1);

namespace Switon\Db;

use JsonSerializable;
use PDO;
use PDOException;
use PDOStatement;
use Psr\EventDispatcher\EventDispatcherInterface;
use Switon\Core\Attribute\Autowired;
use Switon\Core\Json;
use Switon\Core\MakerInterface;
use Switon\Db\Event\DbAbnormal;
use Switon\Db\Event\DbClose;
use Switon\Db\Event\DbConnected;
use Switon\Db\Event\DbConnecting;
use Switon\Db\Exception as DbException;
use Switon\Db\Exception\ConnectionException;
use Switon\Db\Exception\ReadonlyException;
use Switon\Db\Exception\UnsupportedParameterTypeException;
use Throwable;

use function array_keys;
use function array_shift;
use function count;
use function explode;
use function gettype;
use function implode;
use function in_array;
use function is_array;
use function is_bool;
use function is_int;
use function is_scalar;
use function is_string;
use function microtime;
use function preg_match;
use function serialize;
use function str_starts_with;

/**
 * Base PDO-backed connection for DB adapters.
 *
 * Provides lazy connections and cached statements. Only queries outside a transaction
 * and transaction starts can retry once on a lost connection. Writes are never replayed.
 *
 * Guidance: Keep adapter-specific behavior in subclasses; use this base for shared PDO execution, retry, and bind normalization only.
 *
 * Road-signs:
 * - getPdo() opens the lazy connection and dispatches connect events
 * - execute()/query() reuse statements only for matching SQL and normalized parameter keys
 * - convertQuotes() stays adapter-specific in subclasses
 * - upsert() falls back to SELECT plus INSERT/UPDATE when no native syntax exists
 * - close() resets transaction and prepared-statement state
 *
 * @see \Switon\Db\ConnectionInterface
 * @see \Switon\Db\Event\DbConnecting
 * @see \Switon\Db\Event\DbConnected
 * @see \Switon\Db\Exception\ConnectionException
 */
abstract class AbstractConnection implements ConnectionInterface
{
    /** Maximum number of cached prepared statements per connection instance (insertion order). */
    protected const int MAX_PREPARED_STATEMENTS = 8;

    #[Autowired] protected ClientInterface $owner;
    #[Autowired] protected EventDispatcherInterface $eventDispatcher;
    #[Autowired] protected MakerInterface $maker;

    /** Connection URI injected from DB configuration. */
    #[Autowired] protected string $uri;

    protected string $dsn;
    protected string $username;
    protected string $password;
    protected bool $emulate_prepares = false;
    /** @var array<int|string, mixed> PDO connection options */
    protected array $options = [];
    protected ?PDO $pdo = null;
    protected bool $in_transaction = false;
    /** @var array<string, PDOStatement> Prepared statement cache */
    protected array $prepared = [];
    protected bool $readonly = false;
    protected ?float $last_heartbeat = null;

    public function __construct()
    {
        if (isset($this->uri) && preg_match('#[?&]readonly=1(?:&|$)#', $this->uri)) {
            $this->readonly = true;
        }
        $this->options[PDO::ATTR_ERRMODE] = PDO::ERRMODE_EXCEPTION;
        $this->options[PDO::ATTR_EMULATE_PREPARES] = $this->emulate_prepares;
    }

    public function __clone()
    {
        $this->pdo = null;
        $this->in_transaction = false;
        $this->last_heartbeat = null;
        $this->prepared = [];
    }

    public function getOwner(): ClientInterface
    {
        return $this->owner;
    }

    /** Detects the internal value object used for explicit raw upsert expressions. */
    protected function isUpsertExpression(mixed $value): bool
    {
        return $value instanceof UpsertExpression;
    }

    /** Returns the raw SQL expression stored in the internal upsert value object. */
    protected function getUpsertExpression(UpsertExpression $value): string
    {
        return $value->sql;
    }

    protected function connectionLost(PDOException $error): bool
    {
        return str_starts_with((string)($error->errorInfo[0] ?? $error->getCode()), '08')
            || in_array($error->errorInfo[1] ?? null, [2006, 2013], true);
    }

    /**
     * Retry a query or transaction start once on a lost connection.
     *
     * @template T
     *
     * @param callable(): T $operation
     * @param array<string, mixed> $context
     *
     * @return T
     */
    protected function retryOnce(callable $operation, array $context = []): mixed
    {
        try {
            return $operation();
        } catch (PDOException $firstException) {
            if (!$this->connectionLost($firstException)) {
                DbException::raise($firstException, $context);
            }
            try {
                $this->close();
                return $operation();
            } catch (PDOException $retryException) {
                DbException::raise($retryException, $context);
            }
        }
    }

    /**
     * Builds UPDATE assignment clauses and bind values for upsert operations.
     *
     * @param array<string|int, mixed> $updateFieldValues
     * @param array<string, mixed> $insertFieldValues
     * @param array<string, mixed> $bind
     * @param callable(string): string $quoteField
     * @param callable(string): string|null $quoteExpression
     *
     * @return array{0: list<string>, 1: array<string, mixed>}
     */
    protected function prepareUpsertAssignments(
        array $updateFieldValues,
        array $insertFieldValues,
        string $primaryKey,
        string $bindSuffix,
        array $bind,
        callable $quoteField,
        ?callable $quoteExpression = null,
    ): array {
        $quoteExpression ??= fn (string $expression): string => $this->convertQuotes($expression);
        $bindSuffix = $bindSuffix !== '' ? $bindSuffix : '_';

        $updates = [];
        foreach ($updateFieldValues as $key => $value) {
            $field = is_string($key) ? $key : $value;
            if ($primaryKey === $field) {
                continue;
            }

            if ($this->isUpsertExpression($value)) {
                $updates[] = $quoteExpression($this->getUpsertExpression($value));
                foreach ($value->bind as $name => $parameter) {
                    if (array_key_exists($name, $bind) && $bind[$name] !== $parameter) {
                        DbException::raise('Upsert fragment bind "{param}" conflicts with another parameter', ['param' => $name]);
                    }
                    $bind[$name] = $parameter;
                }
                continue;
            }

            $param = $field . $bindSuffix;
            while (array_key_exists($param, $bind)) {
                $param .= $bindSuffix;
            }
            $updates[] = $quoteField($field) . "=:$param";
            $bind[$param] = is_int($key) ? $insertFieldValues[$field] : $value;
        }

        return [$updates, $bind];
    }

    public function getUri(): string
    {
        return $this->uri;
    }

    /**
     * {@inheritDoc}
     */
    public function getVersion(): ?string
    {
        try {
            $v = $this->getPdo()->getAttribute(PDO::ATTR_SERVER_VERSION);
            return is_string($v) && $v !== '' ? $v : null;
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * {@inheritDoc}
     */
    public function ping(): bool
    {
        try {
            // Ensure we are checking a real, active connection.
            // If no PDO instance exists yet, attempt to establish one via getPdo().
            $pdo = $this->pdo ?? $this->getPdo();
            $pdo->query("SELECT 'PING'")->fetchAll();

            return true;
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * Returns an active PDO instance, creating it on first use.
     *
     * @throws \Switon\Db\Exception\ConnectionException
     * @throws PDOException
     */
    protected function getPdo(): PDO
    {
        if ($this->pdo === null) {
            $dsn = $this->dsn;
            $uri = $this->uri;

            $this->eventDispatcher->dispatch(new DbConnecting($this, $dsn, $uri));

            try {
                $params = [$dsn, $this->username, $this->password, $this->options];
                $this->pdo = $pdo = $this->maker->make(PDO::class, $params);
            } catch (PDOException $e) {
                $code = (int)$e->getCode();
                ConnectionException::raise('Database connection failed for "{dsn}": {error}', ['dsn' => $dsn, 'error' => $e->getMessage()], $code, $e);
            }

            $this->eventDispatcher->dispatch(new DbConnected($this, $dsn, $uri, $pdo));
        }

        return $this->pdo;
    }

    /** Escapes identifiers with bracket notation (supports dotted names). */
    protected function escapeIdentifier(string $identifier): string
    {
        $list = [];
        foreach (explode('.', $identifier) as $id) {
            $list[] = str_starts_with($id, '[') ? $id : "[$id]";
        }

        return implode('.', $list);
    }

    /** Prepares a statement on a cache miss. */
    protected function getPrepared(string $sql): PDOStatement
    {
        return $this->getPdo()->prepare($sql);
    }

    /**
     * Executes a prepared statement with normalized bind values.
     *
     * Arrays and JsonSerializable values are JSON-encoded before binding.
     *
     * @param array<string|int, mixed> $bind
     *
     * @throws \Switon\Db\Exception\UnsupportedParameterTypeException
     * @throws PDOException
     */
    protected function executeInternal(string $sql, array $bind): PDOStatement
    {
        $tr = [];
        foreach ($bind as $parameter => $value) {
            // Convert value based on type
            $value = match (true) {
                is_bool($value) => (int)$value,
                is_scalar($value) || $value === null => $value,
                is_array($value) => Json::stringify($value),
                $value instanceof JsonSerializable => Json::stringify($value),
                default => UnsupportedParameterTypeException::raise('Cannot bind parameter of type {type}: only scalar, null, array, and JsonSerializable are supported', ['type' => gettype($value)])
            };

            // Handle parameter naming (positional vs named)
            if (is_int($parameter)) {
                $tr[$parameter] = $value;
            } else {
                $tr[str_starts_with($parameter, ':') ? $parameter : ':' . $parameter] = $value;
            }
        }

        // SQLite retains previously bound values when a later execution omits a key.
        $cacheKey = serialize(array_keys($tr)) . $sql;
        if (!isset($this->prepared[$cacheKey])) {
            if (count($this->prepared) >= self::MAX_PREPARED_STATEMENTS) {
                array_shift($this->prepared);
            }
            $this->prepared[$cacheKey] = $this->getPrepared($sql);
        }
        $statement = $this->prepared[$cacheKey];
        try {
            $statement->execute($tr);
        } catch (PDOException $e) {
            // SQLite can leave a statement unusable after a constraint violation.
            unset($this->prepared[$cacheKey]);
            throw $e;
        }

        $this->last_heartbeat = microtime(true);

        return $statement;
    }

    public function execute(string $sql, array $bind = [], bool $has_insert_id = false): int
    {
        if ($this->readonly) {
            ReadonlyException::raise('Cannot execute write operation on readonly connection');
        }

        $sql = $this->convertQuotes($sql);

        try {
            $rows = $bind ? $this->executeInternal($sql, $bind)->rowCount() : $this->getPdo()->exec($sql);
            return $has_insert_id ? (int)$this->getPdo()->lastInsertId() : $rows;
        } catch (PDOException $exception) {
            // A lost reply cannot tell us whether the server applied the write.
            if (!$this->in_transaction && $this->connectionLost($exception)) {
                $this->close();
            }
            DbException::raise($exception, ['sql' => $sql, 'bind' => $bind]);
        }
    }

    public function query(string $sql, array $bind = [], int $mode = PDO::FETCH_ASSOC): array
    {
        $sql = $this->convertQuotes($sql);

        $operation = function () use ($sql, $bind, $mode): array {
            $statement = $bind ? $this->executeInternal($sql, $bind) : $this->getPdo()->query($sql);

            return $statement->fetchAll($mode);
        };

        if ($this->in_transaction) {
            try {
                return $operation();
            } catch (PDOException $exception) {
                DbException::raise($exception, ['sql' => $sql, 'bind' => $bind]);
            }
        }

        return $this->retryOnce($operation, ['sql' => $sql, 'bind' => $bind]);
    }

    public function close(): void
    {
        if ($this->pdo) {
            $dsn = $this->dsn;
            $uri = $this->uri;
            $pdo = $this->pdo;
            try {
                $this->eventDispatcher->dispatch(new DbClose($this, $dsn, $uri, $pdo));

                if ($this->in_transaction) {
                    $this->in_transaction = false;
                    $this->eventDispatcher->dispatch(new DbAbnormal($this, $dsn, $uri, $pdo));
                }
            } finally {
                $this->in_transaction = false;
                $this->pdo = null;
                $this->last_heartbeat = null;
                $this->prepared = [];
            }
        }
    }

    /** Returns microtime of the last successful DB operation. */
    public function getLastHeartbeat(): ?float
    {
        return $this->last_heartbeat;
    }

    public function begin(): void
    {
        if ($this->readonly) {
            ReadonlyException::raise('Cannot begin transaction on readonly connection');
        }

        $this->retryOnce(function (): void {
            $this->in_transaction = $this->getPdo()->beginTransaction();
        });
    }

    public function rollback(): void
    {
        try {
            $this->pdo?->rollBack();
        } catch (PDOException $e) {
            try {
                $this->close();
            } catch (Throwable) {
                // Discard the connection without masking the original rollback failure.
            }
            throw $e;
        }
        $this->in_transaction = false;
    }

    public function commit(): void
    {
        try {
            $this->pdo?->commit();
        } catch (PDOException $e) {
            // A deferred constraint can reject COMMIT while PDO still holds the transaction.
            try {
                if ($this->pdo->inTransaction()) {
                    $this->rollback();
                } else {
                    $this->in_transaction = false;
                }
            } catch (Throwable) {
                // Discard an uncertain connection without masking the original COMMIT failure.
                try {
                    $this->close();
                } catch (Throwable) {
                    // close() clears the connection even when a listener fails.
                }
            }
            throw $e;
        }
        $this->in_transaction = false;
    }

    public function isInTransaction(): bool
    {
        return $this->in_transaction;
    }

    /**
     * Fallback upsert (SELECT + INSERT/UPDATE), intended for adapters without native upsert.
     *
     * This implementation is not atomic under concurrent writes; competing writers can both pass
     * the existence check and then race on INSERT (duplicate-row or duplicate-key outcomes).
     */
    public function upsert(string $table, array $insertFieldValues, array $updateFieldValues, string $primaryKey): int
    {
        $table = $this->convertQuotes($table);

        // Check if record exists
        $checkSql = "SELECT 1 FROM $table WHERE " . $this->convertQuotes("[$primaryKey]") . "=:pk LIMIT 1";
        $exists = !empty($this->query($checkSql, ['pk' => $insertFieldValues[$primaryKey]]));

        if ($exists) {
            // UPDATE existing record
            [$updates, $bind] = $this->prepareUpsertAssignments(
                $updateFieldValues,
                $insertFieldValues,
                $primaryKey,
                '_upd',
                [],
                fn (string $field): string => $this->convertQuotes("[$field]"),
            );

            $param = 'pk';
            while (array_key_exists($param, $bind)) {
                $param = 'where_' . $param;
            }
            $whereSql = $this->convertQuotes("[$primaryKey]") . "=:$param";
            $bind[$param] = $insertFieldValues[$primaryKey];

            $sql = "UPDATE $table SET " . implode(',', $updates) . " WHERE $whereSql";
            return $this->execute($sql, $bind);
        } else {
            // INSERT new record
            $fields = array_keys($insertFieldValues);
            $insertFields = $this->convertQuotes('[' . implode('],[', $fields) . ']');
            $insertValues = ':' . implode(',:', $fields);

            $sql = "INSERT INTO $table ($insertFields) VALUES ($insertValues)";
            return $this->execute($sql, $insertFieldValues);
        }
    }

    /** Builds a SELECT SQL string from normalized fragment parts in <code>$params</code>. */
    public function buildSql(array $params): string
    {
        $sql = '';

        if (isset($params['fields'])) {
            $sql .= 'SELECT ';

            if (isset($params['distinct'])) {
                $sql .= 'DISTINCT ';
            }

            $sql .= $params['fields'];
        }

        if (isset($params['from'])) {
            $sql .= ' FROM ' . $params['from'];
        }

        if (isset($params['join'])) {
            $sql .= $params['join'];
        }

        if (isset($params['where'])) {
            $sql .= ' WHERE ' . $params['where'];
        }

        if (isset($params['group'])) {
            $sql .= ' GROUP BY ' . $params['group'];
        }

        if (isset($params['having'])) {
            $sql .= ' HAVING ' . $params['having'];
        }

        if (isset($params['order'])) {
            $sql .= ' ORDER BY ' . $params['order'];
        }

        if (isset($params['limit'])) {
            $sql .= ' LIMIT ' . $params['limit'];
        }

        if (isset($params['offset'])) {
            $sql .= ' OFFSET ' . $params['offset'];
        }

        if (isset($params['forUpdate'])) {
            $sql .= ' FOR UPDATE';
        }

        return $sql;
    }
}
