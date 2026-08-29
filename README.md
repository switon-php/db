# Switon DB Package

[![CI](https://img.shields.io/github/actions/workflow/status/switon-php/db/ci.yml?branch=main&label=CI)](https://github.com/switon-php/db/actions/workflows/ci.yml) [![PHP 8.3+](https://img.shields.io/badge/PHP-8.3%2B-777BB4)](https://www.php.net/)

Read from a replica during ordinary requests and switch to the primary when a write must be
visible immediately. The same client API handles direct SQL and table operations.

## Highlights

- Inject one shared client for ordinary calls. Pin a connection only for work that must stay together.
- Express a state change with separate old and new values for the same column.
- Catch unfinished transactions when their transient client is destroyed.

## Installation

```bash
composer require switon/db
```

## Quick Start

With a [configured client](docs/README.md#quick-start) and an `orders` table, mark an order
as paid only while it is pending. Read the result on the same primary connection.

```php
use Switon\Db\ClientInterface;

/** @return array<string, mixed>|null */
function markPaid(ClientInterface $db, int $id): ?array
{
    $primary = $db->getTransient();
    $changed = $primary->update('orders', ['status' => 'paid'], ['id' => $id, 'status' => 'pending']);
    if ($changed === 0) {
        return null;
    }

    return $primary->fetchAll('SELECT [id], [status] FROM [orders] WHERE [id] = :id', ['id' => $id])[0] ?? null;
}
```

Pinning avoids replica lag. Use a transaction when the operations must also commit together.

## Documentation

- [Usage guide](docs/README.md) — Which calls need a pinned connection?
- [Design rationale](docs/design.md) — Why are failed writes never replayed?
- [FAQ](docs/faq.md) — Why did a transaction or guarded update fail?

## License

MIT.
