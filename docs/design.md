# Design Rationale {#design-rationale}

## Why borrow per call? {#stateless-by-default}

A shared client can serve independent callers without holding an idle connection between operations.
A read can use a replica while ordinary writes go to the primary. This also explains why a read
immediately after a write can see an older value.

## Why pin a client? {#explicit-local-scopes}

`getTransient()` reserves a primary connection. Pinning solves read-after-write routing even when
no transaction is needed. Starting a transaction adds a separate obligation to commit or roll back.
A forgotten transaction is reported when the client is destroyed, before another caller can inherit the work.

## How does ORM work join direct SQL? {#separate-transaction-scopes}

An ORM scope binds one logical connection name, possibly on the first operation.
`getCurrentClient()` exposes the same transaction to raw SQL. Starting another transient would
consume another pool slot and place those statements outside the original transaction.

## Why avoid replaying writes? {#safe-portable-sql}

If the server increments a counter and the response is lost, repeating the statement can increment it twice.
The write path reports the failure. Outside an active transaction, the query path and transaction start can
reconnect once on a recognized connection error. Use the query path only for reads. A syntax or constraint
error is reported without reconnecting.

## How are replicas chosen? {#uri-driven-routing}

The first URI supplies the primary. In coroutine mode replicas contribute slots to a shared
last-in, first-out pool. Consecutive reads can reuse the same replica. In synchronous mode one
replica is chosen during setup.

## What can listeners observe? {#events-over-wrappers}

`DbQuerying` and `DbQueried` surround reads. Ordinary writes emit `DbExecuting` and `DbExecuted`
alongside operation-specific events. Upserts have their own `DbUpserting` and `DbUpserted` events.
The built-in `SqlCollector` counts the generic query and execution paths, so its totals exclude upserts.

## See also {#see-also}

- [Usage guide](README.md#quick-start)
- [FAQ](faq.md#db-faq)
- [Transaction error handling](internals/transaction-error-handling-design.md#transaction-error-handling-design)
