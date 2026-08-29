<?php

declare(strict_types=1);

namespace Switon\Db\Tests\PhpStan;

use PDO;
use Switon\Db\Client;
use Switon\Db\ClientInterface;
use Switon\Db\ConnectionInterface;
use Switon\Pooling\PoolGuard;

use function PHPStan\Testing\assertType;

/** @param PoolGuard<Client, ConnectionInterface> $guard */
function checkQueryTypes(PoolGuard $guard, ConnectionInterface $connection): void
{
    assertType('list<array<int|string, mixed>>', $guard->query('SELECT 1 AS id', [], PDO::FETCH_ASSOC));
    assertType('array<mixed>', $connection->query('SELECT id FROM users', [], PDO::FETCH_COLUMN));
    assertType('array<mixed>', $guard->query('SELECT name, id FROM users', [], PDO::FETCH_KEY_PAIR));
    assertType('list<list<mixed>>', $guard->query('SELECT 1 AS id', [], PDO::FETCH_NUM));
    assertType('list<array<int|string, mixed>>', $connection->query('SELECT 1 AS id', [], PDO::FETCH_ASSOC));
}

function checkClientTypes(ClientInterface $client, Client $concrete, bool $fetchId): void
{
    $row = ['name' => 'Ada'];
    assertType('int', $client->insert('users', $row));
    assertType('int', $concrete->insert('users', $row, false));
    assertType('int|string', $client->insert('users', $row, true));
    assertType('int|string', $client->insert('users', $row, $fetchId));
    assertType('list<array<int|string, mixed>>', $client->fetchAll('SELECT * FROM users'));
}
