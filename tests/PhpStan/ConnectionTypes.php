<?php

declare(strict_types=1);

namespace Switon\Db\Tests\PhpStan;

use PDO;
use Switon\Db\Client;
use Switon\Db\ConnectionInterface;
use Switon\Pooling\PoolGuard;

use function PHPStan\Testing\assertType;

/** @param PoolGuard<Client, ConnectionInterface> $guard */
function checkQueryTypes(PoolGuard $guard, ConnectionInterface $connection): void
{
    assertType('list<array<string, mixed>>', $guard->query('SELECT 1 AS id', [], PDO::FETCH_ASSOC));
    assertType('list<list<mixed>>', $guard->query('SELECT 1 AS id', [], PDO::FETCH_NUM));
    assertType('list<array<string, mixed>>', $connection->query('SELECT 1 AS id', [], PDO::FETCH_ASSOC));
}
