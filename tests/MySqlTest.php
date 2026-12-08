<?php

namespace Bayfront\SimplePdo\Tests;

use Bayfront\SimplePdo\Db;
use Bayfront\SimplePdo\DbFactory;
use Bayfront\SimplePdo\Query;
use PHPUnit\Framework\TestCase;

/**
 * Integration tests for MySQL-specific SQL.
 *
 * These are skipped unless the following environment variables are defined:
 * SIMPLE_PDO_MYSQL_HOST, SIMPLE_PDO_MYSQL_PORT, SIMPLE_PDO_MYSQL_DATABASE,
 * SIMPLE_PDO_MYSQL_USER and SIMPLE_PDO_MYSQL_PASSWORD.
 *
 * The database must be safe to use for testing, as a table named "simple_pdo_test" is created and dropped.
 *
 * assertEquals is used where integers are returned from the database, as PHP 8.0 returns them as strings
 * when using emulated prepared statements.
 */
final class MySqlTest extends TestCase
{

    private const TABLE = 'simple_pdo_test';

    private ?Db $db = null;

    protected function setUp(): void
    {

        $host = getenv('SIMPLE_PDO_MYSQL_HOST');

        if (!is_string($host) || $host === '') {
            $this->markTestSkipped('MySQL connection is not configured');
        }

        $this->db = DbFactory::create([
            'mysql' => [
                'adapter' => 'MySql',
                'host' => $host,
                'port' => (int)getenv('SIMPLE_PDO_MYSQL_PORT') ?: 3306,
                'database' => (string)getenv('SIMPLE_PDO_MYSQL_DATABASE'),
                'user' => (string)getenv('SIMPLE_PDO_MYSQL_USER'),
                'password' => (string)getenv('SIMPLE_PDO_MYSQL_PASSWORD'),
                'charset' => 'utf8mb4'
            ]
        ]);

        $this->db->query('DROP TABLE IF EXISTS ' . self::TABLE);
        $this->db->query('CREATE TABLE ' . self::TABLE . ' (
            id INT UNSIGNED NOT NULL PRIMARY KEY,
            name VARCHAR(50) NOT NULL,
            qty INT NOT NULL DEFAULT 0,
            meta JSON NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
        ) DEFAULT CHARSET=utf8mb4');

        $this->db->insert(self::TABLE, ['id' => 1, 'name' => 'Apple', 'qty' => 5, 'meta' => '{"color": "red", "size": {"w": 2}}']);
        $this->db->insert(self::TABLE, ['id' => 2, 'name' => 'banana', 'qty' => 0, 'meta' => '{"color": "yellow"}']);
        $this->db->insert(self::TABLE, ['id' => 3, 'name' => 'Cherry 🍒', 'qty' => 12, 'meta' => null]);

    }

    protected function tearDown(): void
    {

        if ($this->db !== null) {
            $this->db->query('DROP TABLE IF EXISTS ' . self::TABLE);
        }

        $this->db = null;

    }

    private function db(): Db
    {
        return $this->db ?? $this->fail('No Db instance');
    }

    public function testCharset(): void
    {
        $this->assertSame('utf8mb4', $this->db()->single('SELECT @@character_set_connection'));
        $this->assertSame('Cherry 🍒', $this->db()->single('SELECT name FROM ' . self::TABLE . ' WHERE id = 3'));
    }

    public function testInsertOverwrite(): void
    {
        $this->db()->insert(self::TABLE, ['id' => 1, 'name' => 'Apricot']);
        $this->assertSame('Apricot', $this->db()->single('SELECT name FROM ' . self::TABLE . ' WHERE id = 1'));
    }

    public function testQueryBuilder(): void
    {

        $query = $this->db()->table(self::TABLE);

        $this->assertEquals([['id' => 1]], $query->select('id')->where('name', 'sw', 'App')->get());
        $this->assertSame([], $query->reset()->table(self::TABLE)->select('id')->where('name', 'sw', 'app')->get());
        $this->assertEquals([['id' => 1]], $query->reset()->table(self::TABLE)->select('id')->where('name', 'isw', 'app')->get());

        $this->assertEquals([['id' => 1, 'meta' => ['color' => 'red', 'size' => ['w' => '2']]]],
            $query->reset()->table(self::TABLE)->select(['id', 'meta->color', 'meta->size->w'])->where('meta->color', 'eq', 'red')->get());

        $this->assertEquals([1, 2], array_column($query->reset()->table(self::TABLE)->select('id')->where('meta->color', '!null', true)->orderBy(['id'])->get(), 'id'));

        $this->assertSame(3.0, $query->reset()->table(self::TABLE)->aggregate(Query::AGGREGATE_COUNT));

    }

    public function testFunctionsAndRaw(): void
    {

        $query = $this->db()->table(self::TABLE);

        $this->assertSame(3.0, $query->where('created_at', 'le', 'NOW()')->aggregate(Query::AGGREGATE_COUNT));
        $this->assertSame(3.0, $query->reset()->table(self::TABLE)->where('created_at', 'gt', 'DATE_SUB(NOW(), INTERVAL 1 DAY)')->aggregate(Query::AGGREGATE_COUNT));
        $this->assertSame(3.0, $query->reset()->table(self::TABLE)->where('created_at', 'le', Query::raw('NOW() + INTERVAL 1 DAY'))->aggregate(Query::AGGREGATE_COUNT));

        // Not detected as a function, so bound as a value

        $this->assertSame(0.0, $query->reset()->table(self::TABLE)->where('name', 'eq', "LOWER('a') OR 1=1 -- ")->aggregate(Query::AGGREGATE_COUNT));

        // Strict mode binds the value as a string (a string column is used, as MySQL rejects 'NOW()' as a DATETIME value)

        $query->reset()->strict()->table(self::TABLE)->where('name', 'eq', 'NOW()');

        $this->assertSame(['NOW()'], $query->getParameters());
        $this->assertSame(0.0, $query->aggregate(Query::AGGREGATE_COUNT));

        // Strict mode injects a Raw value

        $this->assertSame(3.0, $query->reset()->strict()->table(self::TABLE)->where('created_at', 'le', Query::raw('NOW()'))->aggregate(Query::AGGREGATE_COUNT));

    }

    public function testStrictModeBindsIntegers(): void
    {

        $query = $this->db()->table(self::TABLE);

        // Bound as a string, so compared as a string

        $this->assertSame(0.0, $query->where('name', 'eq', 0)->aggregate(Query::AGGREGATE_COUNT));

        // Bound as an integer in strict mode, so MySQL compares the string column numerically ('Apple' = 0)

        $this->assertSame(3.0, $query->reset()->strict()->table(self::TABLE)->where('name', 'eq', 0)->aggregate(Query::AGGREGATE_COUNT));
        $this->assertSame(1.0, $query->reset()->strict()->table(self::TABLE)->where('qty', 'eq', 12)->aggregate(Query::AGGREGATE_COUNT));

    }

    public function testTransactionRollback(): void
    {

        $db = $this->db();

        try {
            $db->transaction(function (Db $db): void {
                $db->delete(self::TABLE, ['id' => 1]);
                throw new \RuntimeException('Failed');
            });
        } catch (\RuntimeException) {
        }

        $this->assertSame(3, $db->count(self::TABLE));

    }

}
