<?php

declare(strict_types=1);

namespace Bayfront\SimplePdo\Tests;

use Bayfront\SimplePdo\Db;
use Bayfront\SimplePdo\Exceptions\InvalidDatabaseException;
use Bayfront\SimplePdo\Exceptions\QueryException;
use Bayfront\SimplePdo\Exceptions\SimplePdoException;
use Bayfront\SimplePdo\Exceptions\TransactionException;
use Bayfront\SimplePdo\Operator;
use Closure;
use PDO;
use PDOException;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use stdClass;

final class DbTest extends TestCase
{

    private function getPdo(): PDO
    {

        $pdo = new PDO('sqlite::memory:');
        $pdo->exec('CREATE TABLE items (id INTEGER PRIMARY KEY, name TEXT, qty INTEGER, price REAL, note TEXT)');

        return $pdo;

    }

    private function getDb(): Db
    {

        $db = new Db($this->getPdo());

        $db->insert('items', ['id' => 1, 'name' => 'a', 'qty' => 5, 'price' => 1.25, 'note' => null]);
        $db->insert('items', ['id' => 2, 'name' => 'b', 'qty' => 7, 'price' => 2.5, 'note' => 'x']);

        return $db;

    }

    /**
     * @param list<Closure(): mixed> $callbacks
     * @param class-string<SimplePdoException> $exception
     */
    private function assertAllThrow(array $callbacks, string $exception = QueryException::class): void
    {

        foreach ($callbacks as $i => $callback) {

            try {
                $callback();
                $this->fail('Expected ' . $exception . ' for callback ' . $i);
            } catch (SimplePdoException $e) {
                $this->assertInstanceOf($exception, $e);
            }

        }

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
        $pdo = $this->getPdo();
        $db->addConnection($pdo, 'other');

        $this->assertSame(Db::DB_DEFAULT, $db->getCurrentConnectionName());
        $this->assertSame($pdo, $db->getConnection('other'));

        $db->useConnection('other');

        $this->assertSame('other', $db->getCurrentConnectionName());
        $this->assertSame($pdo, $db->getCurrentConnection());
        $this->assertSame(0, $db->count('items'));

        $this->assertAllThrow([
            fn() => $db->addConnection($this->getPdo(), 'other'),
            fn() => $db->useConnection('missing'),
            fn() => $db->getConnection('missing'),
        ], InvalidDatabaseException::class);

    }

    public function testQueryErrorsAreWrapped(): void
    {

        $pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_SILENT]);
        $db = new Db($pdo);

        try {
            $db->query('SELECT * FROM missing_table');
            $this->fail('Expected QueryException');
        } catch (QueryException $e) {
            $this->assertSame('Unable to execute query (SQLSTATE HY000)', $e->getMessage());
            $this->assertInstanceOf(PDOException::class, $e->getPrevious());
        }

    }

    public function testSelectRowSingle(): void
    {

        $db = $this->getDb();

        $this->assertCount(2, $db->select('SELECT * FROM items'));
        $this->assertSame([['name' => 'b']], $db->select('SELECT name FROM items WHERE qty > ?', [5]));
        $this->assertSame(['name' => 'a'], $db->row('SELECT name FROM items WHERE id = :id', ['id' => 1]));
        $this->assertSame(['name' => 'a'], $db->row('SELECT name FROM items WHERE id = :id', [':id' => 1]));

        $row = $db->row('SELECT * FROM items WHERE id = ?', [2], false);
        $this->assertInstanceOf(stdClass::class, $row);
        $this->assertSame('b', $row->name);

        $this->assertFalse($db->row('SELECT * FROM items WHERE id = ?', [99]));
        $this->assertSame(12, $db->single('SELECT SUM(qty) FROM items'));
        $this->assertSame(1, $db->single('SELECT COUNT(*) FROM items WHERE note = ?', [new class {
            public function __toString(): string
            {
                return 'x';
            }
        }]));

    }

    public function testParametersAreTyped(): void
    {

        $db = $this->getDb();

        $this->assertSame(1, $db->single('SELECT ?', [true]));
        $this->assertSame(0, $db->single('SELECT ?', [false]));
        $this->assertNull($db->single('SELECT ?', [null]));
        $this->assertSame('1.5', $db->single('SELECT ?', [1.5]));

        $this->expectException(QueryException::class);
        $db->query('SELECT ?', [['array']]);

    }

    public function testInsertUpdateDelete(): void
    {

        $db = $this->getDb();

        $this->assertSame(1, $db->insert('items', ['id' => 3, 'name' => 'c']));
        $this->assertSame(3, $db->query('UPDATE items SET qty = ?', [0]));
        $this->assertSame(0, $db->query('SELECT * FROM items'));
        $this->assertTrue($db->delete('items', ['id' => 3]));

        $this->assertTrue($db->update('items', ['qty' => 10, 'note' => null], ['id' => 1]));
        $this->assertFalse($db->update('items', ['qty' => 10], ['id' => 99]));
        $this->assertSame(10, $db->single('SELECT qty FROM items WHERE id = 1'));
        $this->assertNull($db->single('SELECT note FROM items WHERE id = 1'));

        $this->assertTrue($db->update('items', ['qty' => 1], ['note' => null]));
        $this->assertSame(1, $db->single('SELECT qty FROM items WHERE id = 1'));

        $this->assertTrue($db->delete('items', ['id' => 1]));
        $this->assertFalse($db->delete('items', ['id' => 1]));
        $this->assertSame(1, $db->count('items'));

    }

    public function testInsertDoesNotOverwriteByDefault(): void
    {

        $db = $this->getDb();

        try {
            $db->insert('items', ['id' => 1, 'name' => 'z']);
            $this->fail('Expected QueryException');
        } catch (QueryException) {
            $this->assertSame('INSERT INTO `items` (`id`, `name`) VALUES (?, ?)', $db->toSql());
        }

        // The upsert syntax is MySQL-only (see MySqlTest)

        try {
            $db->insert('items', ['id' => 1, 'name' => 'z'], true);
        } catch (QueryException) {
        }

        $this->assertSame(
            'INSERT INTO `items` (`id`, `name`) VALUES (?, ?) AS `new_row` ON DUPLICATE KEY UPDATE `id` = `new_row`.`id`, `name` = `new_row`.`name`',
            $db->toSql()
        );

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
        $this->assertSame(3.75, $db->sum('items', 'price'));
        $this->assertSame(0, $db->sum('items', 'qty', ['id' => 99]));

    }

    public function testModifyingAllRowsRequiresAllRows(): void
    {

        $db = $this->getDb();

        $this->assertAllThrow([
            fn() => $db->update('items', ['qty' => 0], []),
            fn() => $db->update('items', ['qty' => 0], 'all'),
            fn() => $db->delete('items', []),
            fn() => $db->delete('items', ''),
        ]);

        $this->assertSame(12, $db->sum('items', 'qty'));

        $this->assertTrue($db->update('items', ['qty' => 0], Db::ALL_ROWS));
        $this->assertSame(2, $db->rowCount());
        $this->assertSame(0, $db->sum('items', 'qty'));

        $this->assertTrue($db->delete('items', Db::ALL_ROWS));
        $this->assertSame(0, $db->count('items'));

    }

    public function testInvalidIdentifiersAreRejected(): void
    {

        $db = $this->getDb();

        $this->assertAllThrow([
            fn() => $db->insert('items; DROP TABLE items', ['id' => 3]),
            fn() => $db->insert('items', ['id) VALUES (1); --' => 3]),
            fn() => $db->update('items', ['qty = 1, name' => 3], ['id' => 1]),
            fn() => $db->delete('items', ['1=1 OR id' => 1]),
            fn() => $db->count('items', ['id`' => 1]),
            fn() => $db->sum('items', 'qty) FROM items; --'),
            fn() => $db->insert('items', []),
            fn() => $db->update('items', [], ['id' => 1]),
        ]);

        $this->assertSame(2, $db->count('items'));

    }

    public function testQueryInfo(): void
    {

        $db = $this->getDb();

        $db->select('SELECT * FROM items WHERE name = ? AND note IS ?', ["it's", null]);

        $this->assertSame('SELECT * FROM items WHERE name = ? AND note IS ?', $db->toSql());
        $this->assertSame("SELECT * FROM items WHERE name = 'it''s' AND note IS NULL", $db->toSql(true));
        $this->assertSame(["it's", null], $db->getParameters());

        $db->select('SELECT * FROM items WHERE id = :id OR qty = :id2', [':id' => 1, 'id2' => '$1']);

        $this->assertSame("SELECT * FROM items WHERE id = 1 OR qty = '$1'", $db->toSql(true));

        $db->insert('items', ['id' => 3, 'name' => 'c']);

        $this->assertSame('3', $db->lastInsertId());
        $this->assertSame(1, $db->rowCount());

    }

    public function testToSqlUsesTheLastQueryConnection(): void
    {

        $db = $this->getDb();
        $other = $this->createStub(PDO::class);
        $other->method('quote')->willReturn('wrong');

        $db->addConnection($other, 'other');

        $db->select('SELECT * FROM items WHERE name = ?', ['a']);
        $db->useConnection('other');

        $this->assertSame("SELECT * FROM items WHERE name = 'a'", $db->toSql(true));

    }

    public function testToSqlSkipsQuotedText(): void
    {

        $db = $this->getDb();

        $db->select("SELECT ':id' AS label, '12:30' AS time, name AS `a:id` FROM items WHERE id = :id", ['id' => 1]);

        $this->assertSame("SELECT ':id' AS label, '12:30' AS time, name AS `a:id` FROM items WHERE id = 1", $db->toSql(true));

    }

    public function testLastInsertIdUsesTheLastQueryConnection(): void
    {

        $db = $this->getDb();
        $other = $this->createStub(PDO::class);
        $other->method('lastInsertId')->willReturn('wrong');

        $db->addConnection($other, 'other');

        $db->insert('items', ['id' => 5, 'name' => 'e']);
        $db->useConnection('other');

        $this->assertSame('5', $db->lastInsertId());

    }

    public function testFetchErrorsAreWrapped(): void
    {

        $pdo = $this->getPdo();
        $pdo->setAttribute(PDO::ATTR_STATEMENT_CLASS, [FailingFetchStatement::class]);

        $db = new Db($pdo);

        FailingFetchStatement::$closed = 0;

        $this->assertAllThrow([
            fn() => $db->select('SELECT * FROM items'),
            fn() => $db->row('SELECT * FROM items'),
            fn() => $db->single('SELECT * FROM items'),
        ]);

        $this->assertSame(3, FailingFetchStatement::$closed);

        try {
            $db->select('SELECT * FROM items');
            $this->fail('Expected QueryException');
        } catch (QueryException $e) {
            $this->assertInstanceOf(PDOException::class, $e->getPrevious());
            $this->assertStringNotContainsString('Fetch failed', $e->getMessage());
        }

    }

    public function testQueryTimeIsRecordedEvenOnFailure(): void
    {

        $db = $this->getDb();

        $before = $db->getTotalQueries();

        try {
            $db->query('SELECT * FROM missing_table');
        } catch (QueryException) {
        }

        $this->assertSame($before + 1, $db->getTotalQueries());
        $this->assertSame($before + 1, $db->getTotalQueries(Db::DB_DEFAULT));
        $this->assertSame(0, $db->getTotalQueries('unknown'));
        $this->assertSame(0.0, $db->getQueryTime(3, 'unknown'));
        $this->assertGreaterThanOrEqual(0.0, $db->getQueryTime());

    }

    public function testTableReturnsQueryWhichRecordsTime(): void
    {

        $db = $this->getDb();
        $db->addConnection($this->getPdo(), 'other');

        $before = $db->getTotalQueries(Db::DB_DEFAULT);

        $rows = $db->table('items')->where('qty', Operator::GREATER_THAN, 5)->get();

        $this->assertSame([['id' => 2, 'name' => 'b', 'qty' => 7, 'price' => 2.5, 'note' => 'x']], $rows);
        $this->assertSame($before + 1, $db->getTotalQueries(Db::DB_DEFAULT));

        $db->useConnection('other');
        $db->table('items')->get();

        $this->assertSame(1, $db->getTotalQueries('other'));

    }

    public function testTransactions(): void
    {

        $db = $this->getDb();

        $this->assertFalse($db->inTransaction());

        $db->beginTransaction();
        $this->assertTrue($db->inTransaction());
        $db->delete('items', ['id' => 1]);
        $db->rollbackTransaction();

        $this->assertFalse($db->inTransaction());
        $this->assertSame(2, $db->count('items'));

        $db->beginTransaction();
        $db->delete('items', ['id' => 1]);
        $db->commitTransaction();

        $this->assertSame(1, $db->count('items'));

        $this->assertAllThrow([
            fn() => $db->commitTransaction(),
            fn() => $db->rollbackTransaction(),
            function () use ($db): void {
                $db->beginTransaction();
                $db->beginTransaction();
            },
        ], TransactionException::class);

        $db->rollbackTransaction();

    }

    public function testTransactionStaysOnItsConnection(): void
    {

        $db = $this->getDb();
        $db->addConnection($this->getPdo(), 'other');

        $db->beginTransaction();
        $db->delete('items', ['id' => 1]);
        $db->useConnection('other');

        $this->assertTrue($db->inTransaction());

        $db->rollbackTransaction();
        $db->useConnection(Db::DB_DEFAULT);

        $this->assertSame(2, $db->count('items'));

    }

    public function testTransactionCallback(): void
    {

        $db = $this->getDb();
        $db->addConnection($this->getPdo(), 'other');

        $result = $db->transaction(function (Db $db): string {
            $db->delete('items', ['id' => 1]);
            $db->useConnection('other');
            return 'done';
        });

        $this->assertSame('done', $result);
        $this->assertSame(Db::DB_DEFAULT, $db->getCurrentConnectionName());
        $this->assertSame(1, $db->count('items'));

        $caught = null;

        try {
            $db->transaction(function (Db $db): void {
                $db->delete('items', ['id' => 2]);
                throw new RuntimeException('Failed');
            });
        } catch (RuntimeException $e) {
            $caught = $e;
        }

        $this->assertSame('Failed', $caught->getMessage());

        $this->assertFalse($db->inTransaction());
        $this->assertSame(1, $db->count('items'));

    }

}
