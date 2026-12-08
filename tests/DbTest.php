<?php

namespace Bayfront\SimplePdo\Tests;

use Bayfront\SimplePdo\Db;
use Bayfront\SimplePdo\Query;
use PDO;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * Tests Db using SQLite, for SQL which is shared with MySQL.
 *
 * assertEquals is used where values are returned from the database, as PHP 8.0 returns SQLite integers as strings.
 */
final class DbTest extends TestCase
{

    private ?Db $db;

    private static function createPdo(): PDO
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->exec('CREATE TABLE items (id INTEGER PRIMARY KEY, name TEXT, qty INTEGER, note TEXT NULL)');
        return $pdo;
    }

    protected function setUp(): void
    {
        $this->db = new Db(self::createPdo());
        $this->db->insert('items', ['id' => 1, 'name' => 'apple', 'qty' => 5], false);
        $this->db->insert('items', ['id' => 2, 'name' => 'banana', 'qty' => 0], false);
        $this->db->insert('items', ['id' => 3, 'name' => 'cherry', 'qty' => 12, 'note' => 'red'], false);
    }

    protected function tearDown(): void
    {
        $this->db = null;
    }

    private function db(): Db
    {
        return $this->db ?? throw new RuntimeException('No Db instance');
    }

    public function testQueries(): void
    {

        $db = $this->db();

        $this->assertEquals([['name' => 'apple'], ['name' => 'cherry']], $db->select('SELECT name FROM items WHERE qty > ? ORDER BY id', [0]));
        $this->assertEquals(['id' => 2, 'name' => 'banana'], $db->row('SELECT id, name FROM items WHERE name = :name', ['name' => 'banana']));
        $this->assertEquals('cherry', $db->single('SELECT name FROM items WHERE id = :id', [':id' => 3])); // Leading ":" is supported
        $this->assertTrue($db->query('UPDATE items SET qty = ? WHERE id = ?', [6, 1]));

        $this->assertSame(3, $db->count('items'));
        $this->assertSame(1, $db->count('items', ['note' => null, 'qty' => 6]));
        $this->assertTrue($db->exists('items', ['name' => 'apple']));
        $this->assertFalse($db->exists('items', ['name' => 'durian']));
        $this->assertSame(18, $db->sum('items', 'qty'));

        $this->assertTrue($db->update('items', ['qty' => 1, 'note' => null], ['id' => 3]));
        $this->assertFalse($db->update('items', ['qty' => 1], ['id' => 99]));

        $this->assertTrue($db->delete('items', ['id' => 2]));
        $this->assertSame(2, $db->count('items'));

    }

    public function testDeleteAllRows(): void
    {
        $this->assertTrue($this->db()->delete('items', Db::ALL_ROWS));
        $this->assertSame(0, $this->db()->count('items'));
    }

    public function testToSqlAndParameters(): void
    {

        $db = $this->db();

        $db->update('items', ['name' => "it's", 'note' => null], ['id' => 1, 'qty' => null]);

        $this->assertSame('UPDATE items SET name=?, note= NULL WHERE id=? AND qty IS NULL', $db->toSql());
        $this->assertSame(["it's", 1], $db->getParameters());
        $this->assertSame("UPDATE items SET name='it''s', note= NULL WHERE id=1 AND qty IS NULL", $db->toSql(true));

        $db->select('SELECT * FROM items WHERE name = :name AND id = :id', ['name' => 'apple', ':id' => 1]);

        $this->assertSame("SELECT * FROM items WHERE name = 'apple' AND id = 1", $db->toSql(true));
        $this->assertSame('SELECT * FROM items WHERE name = :name AND id = :id', $db->toSql());

        $db->count('items', ['name' => 'apple']);

        $this->assertSame(['apple'], $db->getParameters());

    }

    public function testDeprecatedLastQuery(): void
    {

        $db = $this->db();

        $db->select('SELECT * FROM items WHERE name = ? AND note = ? AND id = ?', ['$1?', null, 2]);

        $this->assertSame('SELECT * FROM items WHERE name = $1? AND note =  AND id = 2', $db->getLastQuery());
        $this->assertSame(['$1?', null, 2], $db->getLastParameters());

        $db->delete('items', ['name' => 'DAN']);

        $this->assertSame('DELETE FROM items WHERE name=DAN', $db->getLastQuery());

    }

    public function testTransaction(): void
    {

        $db = $this->db();

        $result = $db->transaction(function (Db $db): string {
            $this->assertTrue($db->inTransaction());
            $db->delete('items', ['id' => 1]);
            return 'done';
        });

        $this->assertSame('done', $result);
        $this->assertFalse($db->inTransaction());
        $this->assertSame(2, $db->count('items'));

        try {

            $db->transaction(function (Db $db): void {
                $db->delete('items', ['id' => 2]);
                throw new RuntimeException('Failed');
            });

            $this->fail('Expected exception');

        } catch (RuntimeException $e) {
            $this->assertSame('Failed', $e->getMessage());
        }

        $this->assertFalse($db->inTransaction());
        $this->assertSame(2, $db->count('items'));

    }

    public function testTransactionRestoresConnection(): void
    {

        $db = $this->db();

        $db->addConnection(self::createPdo(), 'other');

        $db->transaction(function (Db $db): void {
            $db->useConnection('other');
            $db->insert('items', ['id' => 1, 'name' => 'other'], false);
        });

        $this->assertSame(Db::DB_DEFAULT, $db->getCurrentConnectionName());
        $this->assertFalse($db->getConnection('other')->inTransaction());

    }

    public function testTableRecordsQueryTime(): void
    {

        $db = $this->db();

        $total = $db->getTotalQueries();

        $query = $db->table('items');

        $this->assertInstanceOf(Query::class, $query);
        $this->assertEquals([['name' => 'apple']], $query->select('name')->where('id', 'eq', 1)->get());
        $this->assertSame($total + 1, $db->getTotalQueries());
        $this->assertSame($total + 1, $db->getTotalQueries(Db::DB_DEFAULT));

    }

    public function testQueryTime(): void
    {

        $db = $this->db();

        $this->assertIsFloat($db->getQueryTime());
        $this->assertIsFloat($db->getQueryTime(3, Db::DB_DEFAULT));
        $this->assertSame(0.0, $db->getQueryTime(3, 'missing'));

        $db->setQueryTime('other', 1234.5678);

        $this->assertGreaterThanOrEqual(1234.568, $db->getQueryTime());
        $this->assertSame(1234.568, $db->getQueryTime(3, 'other'));
        $this->assertSame(1, $db->getTotalQueries('other'));

    }

    public function testQueryCountsByConnection(): void
    {

        $db = $this->db();

        $db->addConnection(self::createPdo(), 'other');

        $default = $db->getTotalQueries(Db::DB_DEFAULT);

        $db->useConnection('other')->count('items');
        $db->exists('items');
        $db->useConnection(Db::DB_DEFAULT)->count('items');
        $db->setQueryTime('manual', 0.5);
        $db->setQueryTime('manual', 0.25);

        $this->assertSame(2, $db->getTotalQueries('other'));
        $this->assertSame($default + 1, $db->getTotalQueries(Db::DB_DEFAULT));
        $this->assertSame(2, $db->getTotalQueries('manual'));
        $this->assertSame($default + 5, $db->getTotalQueries());
        $this->assertSame(0, $db->getTotalQueries('missing'));
        $this->assertSame(0.75, $db->getQueryTime(2, 'manual'));
        $this->assertGreaterThanOrEqual(0.75, $db->getQueryTime());

    }

    public function testDestructingOneInstanceKeepsSharedConnections(): void
    {

        $other = new Db(self::createPdo(), 'second');

        $this->assertTrue($this->db()->connectionExists('second'));

        unset($other);

        $this->assertTrue($this->db()->connectionExists('second'));
        $this->assertSame(3, $this->db()->count('items'));

    }

    public function testConnectionsAreRemovedWhenNoInstancesRemain(): void
    {

        $this->db = null;

        $db = new Db(self::createPdo(), 'only');

        $this->assertSame(['only'], $db->getConnectionNames());

    }

}
