<?php

declare(strict_types=1);

namespace Switon\Db\Tests\Integration;

use PDO;
use PDOException;
use Psr\EventDispatcher\EventDispatcherInterface;
use Switon\Db\Client;
use Switon\Db\Exception;
use Switon\Db\Exception\TransactionNotClosedException;
use Switon\Db\Fragment\Increment;
use Switon\Db\SqlFragmentInterface;
use Switon\Db\Tests\TestCase;

class PooledSqliteTest extends TestCase
{
    private Client $db;

    protected function setUp(): void
    {
        parent::setUp();
        if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) {
            $this->markTestSkipped('pdo_sqlite is required');
        }

        // Recording DbBegin would keep the transient alive past its last application reference.
        $this->container->set(EventDispatcherInterface::class, new class () implements EventDispatcherInterface {
            public function dispatch(object $event): object
            {
                return $event;
            }
        });
        $this->db = $this->make(Client::class, ['uri' => 'sqlite::memory:?pool_size=1']);
        $this->db->executeInsert('CREATE TABLE orders (id INTEGER PRIMARY KEY, status TEXT)');
    }

    public function testBulkInsertUsesTheFirstRowsColumns(): void
    {
        $this->assertSame(0, $this->db->bulkInsert('orders', []));
        $this->assertSame(2, $this->db->bulkInsert('orders', [
            ['id' => 1, 'status' => 'paid'],
            ['id' => 2, 'extra' => 'ignored'],
        ]));

        $this->assertSame([
            ['id' => 1, 'status' => 'paid'],
            ['id' => 2, 'status' => null],
        ], $this->db->fetchAll('SELECT id, status FROM orders ORDER BY id'));
    }

    public function testUpdateSeparatesOldAndNewValuesForTheSameColumn(): void
    {
        $this->db->insert('orders', ['id' => 1, 'status' => 'pending']);
        $this->db->insert('orders', ['id' => 2, 'status' => 'cancelled']);
        $this->db->update('orders', ['status' => 'paid'], ['status' => 'pending']);
        $this->assertSame(['paid', 'cancelled'], array_column($this->db->fetchAll('SELECT status FROM orders ORDER BY id'), 'status'));
        $this->db->update('orders', ['status' => 'sent'], 'status = :status', ['status' => 'paid']);
        $this->assertSame(['sent', 'cancelled'], array_column($this->db->fetchAll('SELECT status FROM orders ORDER BY id'), 'status'));
    }

    public function testUpdateRejectsColonPrefixedFragmentBindMatchingCondition(): void
    {
        $fragment = $this->createStub(SqlFragmentInterface::class);
        $fragment->method('getExpression')->willReturn('status = :id');
        $fragment->method('getBind')->willReturn([':id' => 2]);

        $this->expectException(Exception::class);
        $this->expectExceptionMessage('conflicts');
        $this->db->update('orders', ['status' => $fragment], ['id' => 1]);
    }

    public function testDeleteKeepsExplicitAndGeneratedParametersSeparate(): void
    {
        $this->db->insert('orders', ['id' => 1, 'status' => '1']);
        $this->assertSame(0, $this->db->delete('orders', ['status = :id', 'id' => 1], ['id' => 2]));
        $this->assertSame(1, $this->db->delete('orders', ['status = :id', 'id' => 1], [':id' => 1]));
    }

    public function testUpsertRejectsConflictingSpellingsOfOneFragmentParameter(): void
    {
        $fragment = $this->createStub(SqlFragmentInterface::class);
        $fragment->method('getExpression')->willReturn('status = :state');
        $fragment->method('getBind')->willReturn(['state' => 'paid', ':state' => 'cancelled']);

        $this->expectException(Exception::class);
        $this->expectExceptionMessage('conflicts');
        $this->db->upsert('orders', ['id' => 1], ['status' => $fragment]);
    }

    public function testUpsertAppliesIncrementOnlyOnConflict(): void
    {
        $this->db->executeUpdate('CREATE TABLE scores (id INTEGER PRIMARY KEY, score INTEGER DEFAULT 0)');
        $update = ['score' => Increment::by(7)];
        $this->db->upsert('scores', ['id' => 1], $update);
        $this->assertSame(0, $this->db->fetchAll('SELECT score FROM scores')[0]['score']);
        $this->db->upsert('scores', ['id' => 1], $update);
        $this->assertSame(7, $this->db->fetchAll('SELECT score FROM scores')[0]['score']);
    }

    public function testUnclosedTransactionIsReportedAndTheNextBorrowerSeesNoChanges(): void
    {
        $tx = $this->db->getTransient();
        $tx->begin();
        $tx->insert('orders', ['id' => 1]);
        try {
            unset($tx);
            $this->fail('The abandoned transaction must be reported');
        } catch (TransactionNotClosedException) {
            $this->assertSame([], $this->db->fetchAll('SELECT * FROM orders'));
        }
    }

    public function testExplicitCloseEndsAllLevelsAndAllowsReuse(): void
    {
        $tx = $this->db->getTransient();
        $tx->begin();
        $tx->begin();
        $tx->insert('orders', ['id' => 1]);
        $tx->close();
        $this->assertFalse($tx->inTransaction());
        $tx->begin();
        $tx->insert('orders', ['id' => 2]);
        $tx->commit();
        unset($tx);
        $this->assertSame([['id' => 2]], $this->db->fetchAll('SELECT id FROM orders'));
    }

    public function testInnerRollbackPreventsOuterCommit(): void
    {
        $tx = $this->db->getTransient();
        $tx->begin();
        $tx->begin();
        $tx->insert('orders', ['id' => 1]);
        $tx->rollback();
        $this->assertTrue($tx->inTransaction());
        try {
            $tx->commit();
            $this->fail('The outer commit must fail');
        } catch (Exception $e) {
            $this->assertStringContainsString('rollback', $e->getMessage());
        }
        $this->assertFalse($tx->inTransaction());
        $this->assertSame([], $tx->fetchAll('SELECT * FROM orders'));
    }

    public function testFailedCommitPreservesThePdoErrorAndCleansTheConnection(): void
    {
        $this->db->executeInsert('PRAGMA foreign_keys = ON');
        $this->db->executeInsert('CREATE TABLE items (order_id INTEGER REFERENCES orders(id) DEFERRABLE INITIALLY DEFERRED)');
        $tx = $this->db->getTransient();
        $tx->begin();
        $tx->insert('items', ['order_id' => 99]);
        try {
            $tx->commit();
            $this->fail('Expected a deferred constraint failure');
        } catch (Exception $e) {
            $this->assertInstanceOf(PDOException::class, $e->getPrevious());
            $this->assertStringContainsString('FOREIGN KEY', $e->getMessage());
        }
        unset($tx);
        $this->assertSame([], $this->db->fetchAll('SELECT * FROM items'));
    }

    public function testConstraintFailureKeepsTheDatabaseAndTheOriginalError(): void
    {
        $this->db->insert('orders', ['id' => 1]);
        try {
            $this->db->insert('orders', ['id' => 1]);
            $this->fail('Expected a duplicate key error');
        } catch (Exception $e) {
            $this->assertStringContainsString('UNIQUE', $e->getMessage());
        }
        $this->assertCount(1, $this->db->fetchAll('SELECT * FROM orders'));
    }

    public function testReplicaRejectsWritesEvenWhenTheUriRequestsWritableAccess(): void
    {
        $db = $this->make(Client::class, ['uri' => 'sqlite::memory:,sqlite::memory:?readonly=0']);
        $replica = $db->getTransient('slave');
        $this->assertSame([['v' => 1]], $replica->fetchAll('SELECT 1 AS v'));
        $this->expectException(\Switon\Db\Exception\ReadonlyException::class);
        $replica->executeUpdate('CREATE TABLE forbidden (id INTEGER)');
    }

    public function testPositionalValuesKeepTheirOrder(): void
    {
        $rows = $this->db->fetchAll('SELECT ? AS a, ? AS b', ['first', 'second']);
        $this->assertSame([['a' => 'first', 'b' => 'second']], $rows);
    }
}
