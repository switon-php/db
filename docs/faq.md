# DB FAQ {#db-faq}

Short answers for configuration, SQL clients, transactions, and common database behavior.

> **Prerequisites:** [DB Package](README.md)

## Transactions and routing {#getting-started}

### Why did I get `TransactionNotClosedException`? {#begin-transient}

A transient went out of scope with an active transaction. Check early returns and exception
paths after `begin()`. If a destructor throws while another exception is unwinding, inspect
`getPrevious()` for the original failure. During PHP shutdown an uncaught destructor exception
can terminate the process. Finish the transaction explicitly in the [owning scope](README.md#transaction-errors).

### Why did the outer commit fail after an inner rollback? {#nested-rollback}

Direct clients share one physical transaction across nested calls. An inner rollback marks
the whole transaction for rollback. There are no savepoints. The ORM manager rejects nesting
at `begin()`.

### Why are reads stale right after a write? {#stale-read}

The shared client can read from a replica. Use the same `getTransient('default')` client for
the write and the following read. See [transient connections](README.md#transient-connections).

### Why is my one-slot pool still busy after commit? {#transient-client}

A transient holds the connection for its lifetime. Use the same transient for the next call,
or release the last reference before borrowing through the shared client.

## Configuration {#configuration}

### How do I configure more than one database? {#multiple-connections}

Use named `Switon\Di\Factory` entries under `Switon\Db\ClientInterface`, then inject the matching property name.

### How do prefixes work? {#prefixes}

Set `prefix=app_` in the URI. High-level CRUD helpers apply it automatically; manual SQL stays manual.

### How do I inspect the current option surface? {#inspect-options}

Run `bash bin/console config:options 'Switon\Db\ClientInterface'`.
It shows the current concrete class and top-level injected properties.

### How do I wire read replicas? {#wire-replicas}

Use a multi-URI `default.uri`. The first URI is the primary. The rest are replicas marked
`readonly=1` automatically.
See [Connection Topology](README.md#connection-topology).

## Troubleshooting {#troubleshooting}

### Why do `update()` and `delete()` reject my condition? {#unsafe-operation}

They require a real condition to avoid accidental full-table writes. Use `updateBySql()` or `deleteBySql()` when a
broad operation is deliberate.

### What should I check first when a connection fails? {#connection-errors}

Run `bash bin/console db:ping` or `bash bin/console db:info`. Both use the read route, which
can reach a replica. A successful check does not establish that the primary accepts writes.
The explicit `--uri` option on `db:info` can expose credentials.
