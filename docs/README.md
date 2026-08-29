# DB Package {#db-package}

`switon/db` gives Switon apps direct SQL with named binds, a stateless default client, pinned transient connections for
local transactions, and optional read/write routing.

For a searchable list, consider [Query filters](https://github.com/switon-php/query/blob/main/docs/README.md#where)
and [pagination](https://github.com/switon-php/query/blob/main/docs/README.md#pagination) before writing SQL.
`switon/query` keeps `0` in `status?` and searches either column with `name,email*=?` using SQL `LIKE`.
For mapped entities, [ORM repositories](https://github.com/switon-php/orm/blob/main/docs/README.md#page-binding)
accept a bound page. Both packages are optional.

**Key features:**

- **Direct SQL contract:** inject `Switon\Db\ClientInterface` and use named placeholders.
- **Stateless by default:** ordinary reads and writes borrow a connection per call.
- **Pinned local scopes:** `getTransient('default')` keeps one connection for a transaction or read-after-write check.
- **Read/write routing:** reads can use replicas while writes stay on the master path.
- **Portable SQL and observability:** `[identifier]` quoting and lifecycle events keep SQL portable and inspectable.

---

## Installation {#installation}

**Requirements:** PHP 8.3+, `ext-pdo`, and a PDO driver for your database.

```bash
composer require switon/db
```

---

## Quick Start {#quick-start}

- Configure one database.
- Inject the client.
- Use parameterized SQL.

```yaml
# switon.yml
Switon\Db\ClientInterface:
  class: Switon\Di\Factory
  default:
    uri: mysql://localhost/myapp
```

```php
namespace App\Service;

use Switon\Core\Attribute\Autowired;
use Switon\Db\ClientInterface;

final class UserService
{
    #[Autowired] protected ClientInterface $db;

    /** @return array<string, mixed>|null */
    public function findById(int $id): ?array
    {
        $rows = $this->db->fetchAll(
            'SELECT [id], [name] FROM [users] WHERE [id] = :id',
            ['id' => $id],
        );

        return $rows[0] ?? null;
    }
}
```

- If one local scope must keep the same connection, pin a transient client:

```php
$tx = $this->db->getTransient('default');
$tx->begin();

try {
    $tx->insert('users', ['name' => 'Jane']);
    $tx->commit();
} catch (\Throwable $e) {
    $tx->rollback();
    throw $e;
}
```

- Use `getTransient('default')` for transactions and read-after-write checks.
- `auto` and `slave` are read-routing hints, not transaction scopes.
- For most apps, one `default.uri` and one injected client are enough.

---

## Core Concepts {#core-concepts}

### Transient Connections {#transient-connections}

The shared `ClientInterface` is the ordinary path.

- Use `getTransient('default')` when one local scope needs transaction state or read-after-write consistency.
- Use `getTransient('auto')` only when you want the read side to pick `slave` when a replica exists.
- Use `getTransient('slave')` only when you want to force a replica read and can tolerate fallback to `default` when no
  replica exists.

The transient holds its slot until its last reference is released. Both `commit()` and `rollback()`
end transaction work while the client stays pinned. A call on the original shared client
can borrow a different connection, so use `$tx` throughout the transaction.

In an ORM scope, call `Switon\Orm\TransactionManagerInterface::getCurrentClient($connection)`
after the ORM has bound that connection. A fresh transient would start independent work.

### What if a transaction does not finish? {#transaction-errors}

- Pair each `begin()` with `commit()` or `rollback()`. On the direct client, `rollback()` is safe
  when no transaction is active. Explicit `close()` cancels all open levels.
- Nested calls share one database transaction. An inner rollback prevents the outer commit.
  The outer `commit()` rolls everything back and throws `Switon\Db\Exception`.
- Destroying a transient with an open transaction attempts a rollback. Cleanup failures propagate.
  If cleanup succeeds, the client raises `Switon\Db\Exception\TransactionNotClosedException`.
  The client attempts to roll back before returning the slot. Handle errors inside the owning scope,
  as shown in the [transaction example](#quick-start).
- A failed write is never automatically replayed. If the connection drops before a reply,
  verify the result before deciding whether to repeat the operation.

### Read/Write Paths {#read-write-paths}

- `fetchAll()` may read from a replica when the topology has one.
- `bulkInsert('users', $rows)` sends one INSERT and returns the affected row count. An empty batch returns zero.
  The first row determines the columns. Later rows supply `NULL` for missing keys and ignore extra keys.
- `insert()`, `update()`, `upsert()`, and `delete()` use the write path.
- `executeInsert()` / `executeUpdate()` / `executeDelete()` and `insertBySql()` / `updateBySql()` / `deleteBySql()` are
  the direct SQL entrypoints.
- `insert(..., true)` returns the inserted ID instead of the affected-row count.
- `[identifier]` notation keeps manual SQL portable across supported drivers.

### How do I change a value only if it still matches? {#conditional-update}

```php
$changed = $db->update('orders', ['status' => 'paid'], ['id' => $id, 'status' => 'pending']);
```

The old and new values use separate parameters. Check the affected row count to see whether
the transition happened. Use named binds in SQL or pass a zero-based list for `?` placeholders.

### Connection Topology {#connection-topology}

- Start with one `default.uri`.
- Add more only when different services need different databases, or when one `uri` should become master plus replicas.

A multi-URI `default.uri` treats the first URI as master and the rest as replicas.

```yaml
# switon.yml
Switon\Db\ClientInterface:
  class: Switon\Di\Factory
  default:
    uri: mysql://primary/app,mysql://replica1/app,mysql://replica2/app
```

- Use this shape when reads may go to replicas and writes stay on the first URI.

---

## Configuration {#configuration}

Use URI strings in this shape:

```text
driver://username:password@host:port/database?options
```

Common examples:

```text
mysql://localhost/myapp
pgsql://postgres:password@localhost/myapp
sqlite:///path/to/database.db
sqlite::memory:
```

The package also supports `mssql://...`.

Stable query options live inside `uri`:

- `pool_size=4/8` gives the primary four slots. In coroutine mode each replica contributes eight slots to a shared pool. Synchronous mode selects one replica and gives it one slot.
- `timeout` controls pool acquisition timeout
- `prefix` applies table prefixes to high-level CRUD helpers
- `charset`, `readonly`, and `emulate_prepares` are adapter-specific options
- replica URIs get `readonly=1` automatically when the pool parser builds slave connections

---

## Option Discovery {#option-discovery}

Use the current option surface directly:

```bash
bash bin/console config:options 'Switon\Db\ClientInterface'
```

---

## Keep in Mind {#keep-in-mind}

- `fetchAll()` may hit a replica; pin a transient client when immediate consistency matters.
- `update()` and `delete()` reject empty conditions and single-word conditions to avoid accidental full-table writes.
- Pass `'FALSE'` as the condition to `delete()` for a deliberate no-op. The helper supplies `WHERE`.
- `allocateIds()` must run outside transactions.
- `config:options` is the fastest way to confirm the current binding and option surface.
- Use a transient for transaction work. The ORM transaction manager rejects nested scopes.

---

## Next {#next}

- **Common questions:** [FAQ](faq.md#db-faq)
- **Why the package is shaped this way:** [Design Rationale](design.md#design-rationale)
- **Testing patterns:** [Testing](testing.md#testing-database-code)
- **Cross-driver internals (quoting, transaction errors):** [DB internals](internals/README.md)
