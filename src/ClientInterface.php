<?php

declare(strict_types=1);

namespace Switon\Db;

use Switon\Core\Attribute\AiEntry;

/**
 * Database client for direct SQL, prefixed CRUD and local transactions.
 *
 * CRUD methods apply the configured prefix to their table argument. In complete SQL
 * statements passed to <code>fetchAll()</code> or <code>execute*</code>, supply the full table name.
 * Adapters translate <code>[name]</code> into driver-specific identifier quoting.
 *
 * Guidance: Prefer ORM repositories for domain persistence. Use a transient client for a local transaction.
 *
 * Road-signs:
 * - SQL query builder / joins / pagination: QueryInterface (switon/query)
 * - ORM persistence: RepositoryInterface / EntityManagerInterface (switon/orm)
 * - transactions across repositories: TransactionManagerInterface
 * - named database connections: NamedLookupInterface
 * - atomic field updates: SqlFragmentInterface / Increment
 *
 * @see \Switon\Db\SqlFragmentInterface
 * @see \Switon\Db\Fragment\Increment
 * @see \Switon\Orm\RepositoryInterface
 * @see \Switon\Db\Client
 * @see \Switon\Di\NamedLookupInterface
 * @see \Switon\Orm\EntityManagerInterface
 * @see \Switon\Query\QueryInterface
 * @see \Switon\Query\Query::execute()
 * @see \Switon\Orm\TransactionManagerInterface
 */
#[AiEntry('db', 'database', 'sql')]
interface ClientInterface
{
    /**
     * Returns the configured table prefix.
     *
     * @return string Empty string when no prefix is configured
     */
    public function getPrefix(): string;

    /**
     * Return database server version string when available.
     *
     * @return string|null Version string or null if not available
     */
    public function getVersion(): ?string;

    /**
     * Return URI for inspection.
     *
     * @return string|null URI or null when not available
     */
    public function getUri(): ?string;

    /**
     * Execute INSERT SQL statement with parameter binding.
     *
     * @param string $sql INSERT SQL statement with named parameters (:param)
     * @param array<string, mixed> $bind Parameter values keyed by parameter name (without :)
     *
     * @return int Number of affected rows
     *
     * @throws \Switon\Db\Exception On database errors
     */
    public function executeInsert(string $sql, array $bind = []): int;

    /**
     * Atomic inventory reservation for a unique SKU and a positive quantity:
     * <code>
     * return $this->db->executeUpdate(
     *     'UPDATE inventory SET stock = stock - :qty WHERE sku = :sku AND stock >= :minimum',
     *     ['sku' => $sku, 'qty' => $quantity, 'minimum' => $quantity]
     * ) === 1;
     * </code>
     *
     * @param string $sql UPDATE SQL statement with named parameters (:param)
     * @param array<string, mixed> $bind Parameter values keyed by parameter name (without :)
     *
     * @return int Number of affected rows
     *
     * @throws \Switon\Db\Exception On database errors
     */
    public function executeUpdate(string $sql, array $bind = []): int;

    /**
     * Execute DELETE SQL statement with parameter binding.
     *
     * @param string $sql DELETE SQL statement with named parameters (:param)
     * @param array<string, mixed> $bind Parameter values keyed by parameter name (without :)
     *
     * @return int Number of affected rows
     *
     * @throws \Switon\Db\Exception On database errors
     */
    public function executeDelete(string $sql, array $bind = []): int;

    /**
     * Execute SELECT query and return all rows.
     *
     * A shared client uses the read pool when configured. To read your own
     * uncommitted writes, call `fetchAll()` on the client that began the transaction.
     *
     * @param string $sql SELECT SQL statement with named parameters (:param)
     * @param array<string, mixed> $bind Parameter values keyed by parameter name (without :)
     *
     * @return list<array<int|string, mixed>> Associative result rows, empty list if no results
     *
     * @throws \Switon\Db\Exception On database errors
     */
    public function fetchAll(string $sql, array $bind = []): array;

    /**
     * Insert a single record into a table.
     *
     * Applies table prefix automatically.
     *
     * @param string $table Table name (prefix will be automatically applied)
     * @param array<string, mixed> $record Associative array of column => value pairs
     * @param bool $fetchInsertId Whether to return inserted ID instead of affected rows
     *
     * @return ($fetchInsertId is true ? int|string : int) Inserted ID (large IDs may be strings) or affected row count. Empty records return 0.
     *
     * @throws \Switon\Db\Exception On database errors
     */
    public function insert(string $table, array $record, bool $fetchInsertId = false): int|string;

    /**
     * Insert a batch into a prefixed table in one statement.
     *
     * The first record defines the columns. Missing values in later records
     * become SQL NULL. Additional keys in those records are ignored.
     *
     * @param array<int, array<string, mixed>> $records Rows keyed by column name
     *
     * @return int Affected rows, or zero for an empty batch
     */
    public function bulkInsert(string $table, array $records): int;

    /**
     * Insert records using custom SQL fragment.
     *
     * Use this for custom INSERT expressions while preserving prefix handling.
     *
     * @param string $table Table name (prefix will be automatically applied)
     * @param string $sql SQL fragment (everything after "INSERT INTO table_name")
     * @param array<string, mixed> $bind Parameter values keyed by parameter name (without :)
     *
     * @return int Number of affected rows
     *
     * @throws \Switon\Db\Exception On database errors
     */
    public function insertBySql(string $table, string $sql, array $bind = []): int;

    /**
     * Update records in a table with conditions.
     *
     * Rejects empty/unsafe conditions to prevent full-table updates.
     *
     * @param string $table Table name (prefix will be automatically applied)
     * @param array<string|int, mixed> $fieldValues Associative array of column => value pairs (supports SqlFragmentInterface objects)
     * @param string|array<string|int, mixed> $conditions WHERE conditions (associative array or raw SQL strings)
     * @param array<string, mixed> $bind Additional parameter values for conditions
     *
     * @return int Number of affected rows; returns 0 when $fieldValues is empty
     *
     * @throws \Switon\Db\Exception\UnsafeOperationException If $conditions is empty
     * @throws \Switon\Db\Exception On database errors
     */
    public function update(string $table, array $fieldValues, string|array $conditions, array $bind = []): int;

    /**
     * Update records using custom SQL fragment.
     *
     * Use this for custom UPDATE expressions while preserving prefix handling.
     *
     * @param string $table Table name (prefix will be automatically applied)
     * @param string $sql SQL fragment (everything after "UPDATE table_name SET")
     * @param array<string, mixed> $bind Parameter values keyed by parameter name (without :)
     *
     * @return int Number of affected rows
     *
     * @throws \Switon\Db\Exception On database errors
     */
    public function updateBySql(string $table, string $sql, array $bind = []): int;

    /**
     * Insert or update a record based on primary key existence.
     *
     * Uses adapter-native upsert when available, otherwise fallback logic.
     * Associative entries use <code>column => value</code> semantics and bind regular values,
     * including strings. Integer keys mean "reuse the INSERT value of this field". To pass a
     * raw SQL update expression, use <code>SqlFragmentInterface</code>; field names are stringified from keys.
     *
     * @param string $table Table name (prefix will be automatically applied)
     * @param array<string, mixed> $insertFieldValues Values to use for INSERT operation
     * @param array<string|int, mixed> $updateFieldValues Values to use for UPDATE operation (empty = use insert values).
     *                                                     String keys bind the given value to that column. Integer keys
     *                                                     reuse the matching value from <code>$insertFieldValues</code>.
     *                                                     <code>SqlFragmentInterface</code> values MUST use string keys.
     * @param string|null $primaryKey Primary key field name (null = use first insert field)
     *
     * @return int Number of affected rows (1 for insert, 0-1 for update)
     *
     * @throws \Switon\Db\Exception On database errors
     */
    public function upsert(string $table, array $insertFieldValues, array $updateFieldValues = [], ?string $primaryKey = null): int;

    /**
     * Delete records from a table with conditions.
     *
     * Rejects empty/unsafe conditions to prevent full-table deletes.
     *
     * @param string $table Table name (prefix will be automatically applied)
     * @param string|array<string|int, mixed> $conditions WHERE conditions (associative array or raw SQL strings)
     * @param array<string, mixed> $bind Additional parameter values for conditions
     *
     * @return int Number of affected rows
     *
     * @throws \Switon\Db\Exception\UnsafeOperationException If $conditions is empty or unsafe
     * @throws \Switon\Db\Exception On database errors
     */
    public function delete(string $table, string|array $conditions, array $bind = []): int;

    /**
     * Delete records using custom SQL fragment.
     *
     * Use this for custom DELETE expressions while preserving prefix handling.
     *
     * @param string $table Table name (prefix will be automatically applied)
     * @param string $sql SQL fragment (everything after "DELETE FROM table_name")
     * @param array<string, mixed> $bind Parameter values keyed by parameter name (without :)
     *
     * @return int Number of affected rows
     *
     * @throws \Switon\Db\Exception On database errors
     */
    public function deleteBySql(string $table, string $sql, array $bind = []): int;

    /**
     * Begin a database transaction.
     *
     * Supported on transient clients returned by {@see self::getTransient()}.
     * Use <code>getTransient('default')</code> for transactional writes.
     * Nested calls share one physical transaction without savepoints.
     * Destroying the client with an open transaction propagates any cleanup failure.
     * Successful cleanup raises {@see \Switon\Db\Exception\TransactionNotClosedException}.
     *
     * @throws \Switon\Db\Exception On transaction start failure
     */
    public function begin(): void;

    /**
     * Check if currently within a transaction.
     *
     * @return bool True if within transaction, false otherwise
     */
    public function inTransaction(): bool;

    /**
     * Rollback the current transaction.
     *
     * Supported on transient clients. Calling rollback without an active
     * transaction is a no-op. An inner rollback makes the outer transaction rollback-only.
     *
     * @throws \Switon\Db\Exception On database rollback errors
     *
     * @see \Switon\Orm\TransactionManagerInterface::rollback() For ORM-level transaction rollback
     */
    public function rollback(): void;

    /**
     * Commit the current transaction.
     *
     * Supported on transient clients. Commits when transaction nesting level
     * reaches zero. After an inner rollback, the outer commit rolls back and throws.
     *
     * @throws \Switon\Db\Exception\NoActiveTransactionException If no active transaction
     * @throws \Switon\Db\Exception On database commit errors
     */
    public function commit(): void;

    /**
     * Get table metadata including structure and constraints.
     *
     * Always queries the database and does not cache metadata.
     * Keys in returned tuple match <code>Client::METADATA_*</code> constants.
     *
     * @param string $table Table name (prefix will be automatically applied)
     *
     * @return array{0: array<string, string>, 1: list<string>, 2: string|null, 3: list<string>} Metadata array with structure information
     *
     * @throws \Switon\Db\Exception On database errors or if table doesn't exist
     */
    public function getMetadata(string $table): array;

    /**
     * Get list of all tables in database or schema.
     *
     * Always queries the database and applies configured table-prefix filtering.
     * Pass plain schema/database name (without quoting).
     *
     * @param string|null $schema Schema/database name (null = default schema)
     *
     * @return list<string> Array of table names (with prefix removed if applicable)
     *
     * @throws \Switon\Db\Exception On database errors
     */
    public function getTables(?string $schema = null): array;

    /**
     * Build SQL query from parameter array.
     *
     * Constructs SQL queries from structured parameter arrays. Used by
     * query builders and ORM implementations.
     *
     * @param array<string, mixed> $params Query parameters structure (adapter-specific format)
     *
     * @return string Generated SQL query string
     *
     * @throws \Switon\Db\Exception On invalid parameters or SQL generation errors
     */
    public function buildSql(array $params): string;

    /**
     * Create transient client with dedicated connection.
     *
     * Each call borrows a new connection, even on a transient client. Reuse the returned
     * client for all statements in one transaction. Both `slave` and `auto` fall back
     * to `default` when no replica is configured.
     *
     * @param string $type Pool type: 'default', 'slave', or 'auto' (auto uses slave if available; not suitable for transactions)
     *
     * @return static Transient client instance
     *
     * @throws \Switon\Pooling\Exception\BusyException If pool is busy
     */
    public function getTransient(string $type = 'default'): static;

    /**
     * Allocate a range of auto-increment IDs for batch insert operations.
     *
     * Uses database-specific sequence/auto-increment allocation and returns
     * inclusive range <code>[startId, endId]</code>.
     * Uses a separate master connection and should be used outside transactions.
     *
     * @param string $table Table name (prefix will be automatically applied)
     * @param string $primaryKey Primary key column name (for sequence detection in PostgreSQL)
     * @param int $count Number of IDs to allocate
     *
     * @return array{int, int} Array with [startId, endId] (both inclusive)
     *
     * @throws \Switon\Db\Exception If concurrent modification detected
     * @throws \Switon\Db\Exception On database errors or if table doesn't exist
     */
    public function allocateIds(string $table, string $primaryKey, int $count): array;

    /**
     * Abort outstanding work on this client.
     *
     * Rolls back all open levels. A transient keeps its pool slot until destruction.
     *
     * @throws \Switon\Db\Exception On connection close errors (rare)
     */
    public function close(): void;
}
