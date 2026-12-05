<?php

declare(strict_types=1);

namespace Bayfront\SimplePdo\Tests;

use Bayfront\SimplePdo\Db;
use Bayfront\SimplePdo\Exceptions\InvalidDatabaseException;
use Bayfront\SimplePdo\Exceptions\QueryException;
use PDO;
use PDOException;
use PHPUnit\Framework\TestCase;

class DbTest extends TestCase
{

    private function getPdo(): PDO
    {

        $pdo = new PDO('sqlite::memory:');
        $pdo->exec('CREATE TABLE items (id INTEGER PRIMARY KEY, name TEXT, qty INTEGER, note TEXT)');

        return $pdo;

    }

    private function getDb(): Db
    {

        $db = new Db($this->getPdo());

        $db->insert('items', ['id' => 1, 'name' => 'a', 'qty' => 5, 'note' => null], false);
        $db->insert('items', ['id' => 2, 'name' => 'b', 'qty' => 7, 'note' => 'x'], false);

        return $db;

    }

    public function testConnectionsAreNotSharedBetweenInstances(): void
    {

        $db1 = new Db($this->getPdo(), 'one');
        $db2 = new Db($this->getPdo(), 'two');

        $this->assertSame(['one'], $db1->getConnectionNames());
        $this->assertSame(['two'], $db2->getConnectionNames());

        unset($db1);

        $this->assertTrue($db2->connectionExists('two'));

    }

    public function testAddAndUseConnection(): void
    {

        $db = $this->getDb();
        $db->addConnection($this->getPdo(), 'other');

        $this->assertSame(Db::DB_DEFAULT, $db->getCurrentConnectionName());

        $db->useConnection('other');

        $this->assertSame('other', $db->getCurrentConnectionName());
        $this->assertSame(0, $db->count('items'));

        $this->expectException(InvalidDatabaseException::class);
        $db->addConnection($this->getPdo(), 'other');

    }

    public function testErrorModeIsForcedToExceptions(): void
    {

        $pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_SILENT]);
        $db = new Db($pdo);

        $this->expectException(PDOException::class);
        $db->query('SELECT * FROM missing_table');

    }

    public function testSelectRowSingle(): void
    {

        $db = $this->getDb();

        $this->assertCount(2, $db->select('SELECT * FROM items'));
        $this->assertSame('b', $db->select('SELECT * FROM items WHERE qty > ?', [5])[0]['name']);
        $this->assertSame('a', $db->row('SELECT * FROM items WHERE id = :id', ['id' => 1])['name']);
        $this->assertSame('b', $db->row('SELECT * FROM items WHERE id = ?', [2], false)->name);
        $this->assertFalse($db->row('SELECT * FROM items WHERE id = ?', [99]));
        $this->assertEquals(12, $db->single('SELECT SUM(qty) FROM items'));

    }

    public function testInsertUpdateDelete(): void
    {

        $db = $this->getDb();

        $this->assertTrue($db->update('items', ['qty' => 10, 'note' => null], ['id' => 1]));
        $this->assertFalse($db->update('items', ['qty' => 10], ['id' => 99]));
        $this->assertSame(10, (int)$db->single('SELECT qty FROM items WHERE id = 1'));
        $this->assertNull($db->single('SELECT note FROM items WHERE id = 1'));

        $this->assertTrue($db->update('items', ['qty' => 1], ['note' => null]));
        $this->assertSame(1, (int)$db->single('SELECT qty FROM items WHERE id = 1'));

        $this->assertTrue($db->delete('items', ['id' => 1]));
        $this->assertFalse($db->delete('items', ['id' => 1]));
        $this->assertSame(1, $db->count('items'));

    }

    public function testCountExistsSum(): void
    {

        $db = $this->getDb();

        $this->assertSame(2, $db->count('items'));
        $this->assertSame(1, $db->count('items', ['note' => null]));
        $this->assertTrue($db->exists('items', ['name' => 'a']));
        $this->assertFalse($db->exists('items', ['name' => 'z']));
        $this->assertSame(12, $db->sum('items', 'qty'));
        $this->assertSame(7, $db->sum('items', 'qty', ['id' => 2]));

    }

    public function testUpdateWithoutConditionsUpdatesAllRows(): void
    {

        $db = $this->getDb();

        $this->assertTrue($db->update('items', ['qty' => 0], []));
        $this->assertSame(2, $db->rowCount());
        $this->assertSame(0, $db->sum('items', 'qty'));

    }

    public function testInvalidIdentifiersAreRejected(): void
    {

        $db = $this->getDb();

        foreach ([
                     fn() => $db->insert('items; DROP TABLE items', ['id' => 3]),
                     fn() => $db->insert('items', ['id) VALUES (1); --' => 3]),
                     fn() => $db->update('items', ['qty = 1, name' => 3], ['id' => 1]),
                     fn() => $db->delete('items', ['1=1 OR id' => 1]),
                     fn() => $db->count('items', ['id`' => 1]),
                     fn() => $db->sum('items', 'qty) FROM items; --'),
                     fn() => $db->insert('items', []),
                     fn() => $db->update('items', [], ['id' => 1]),
                 ] as $callback) {

            try {
                $callback();
                $this->fail('Expected QueryException');
            } catch (QueryException) {
                $this->addToAssertionCount(1);
            }

        }

        $this->assertSame(2, $db->count('items'));

    }

    public function testQueryInfo(): void
    {

        $db = $this->getDb();

        $db->select('SELECT * FROM items WHERE name = ? AND note IS ?', ["it's", null]);

        $this->assertSame('SELECT * FROM items WHERE name = ? AND note IS ?', $db->getLastQuery());
        $this->assertSame("SELECT * FROM items WHERE name = 'it''s' AND note IS NULL", $db->getLastQuery(true));
        $this->assertSame(["it's", null], $db->getLastParameters());

        $db->select('SELECT * FROM items WHERE id = :id OR qty = :id2', ['id' => 1, 'id2' => '$1']);

        $this->assertSame("SELECT * FROM items WHERE id = 1 OR qty = '$1'", $db->getLastQuery(true));

    }

    public function testQueryTimeIsRecordedEvenOnFailure(): void
    {

        $db = $this->getDb();

        $before = $db->getTotalQueries();

        try {
            $db->query('SELECT * FROM missing_table');
        } catch (PDOException) {
        }

        $this->assertSame($before + 1, $db->getTotalQueries());
        $this->assertSame($before + 1, $db->getTotalQueries(Db::DB_DEFAULT));
        $this->assertSame(0, $db->getTotalQueries('unknown'));
        $this->assertGreaterThanOrEqual(0.0, $db->getQueryTime());

        $db->setQueryTime('manual', 1.5);

        $this->assertSame(1.5, $db->getQueryTime(3, 'manual'));
        $this->assertSame(1, $db->getTotalQueries('manual'));

    }

    public function testTransactions(): void
    {

        $db = $this->getDb();

        $db->beginTransaction();
        $db->delete('items', ['id' => 1]);
        $db->rollbackTransaction();

        $this->assertSame(2, $db->count('items'));

        $db->beginTransaction();
        $db->delete('items', ['id' => 1]);
        $db->commitTransaction();

        $this->assertSame(1, $db->count('items'));

    }

}
