<?php

declare(strict_types=1);

namespace Bayfront\SimplePdo\Tests;

use Bayfront\SimplePdo\Aggregate;
use Bayfront\SimplePdo\Db;
use Bayfront\SimplePdo\DbFactory;
use Bayfront\SimplePdo\Exceptions\QueryException;
use Bayfront\SimplePdo\Exceptions\UnableToConnectException;
use Bayfront\SimplePdo\Operator;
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
 */
final class MySqlTest extends TestCase
{

    private const string TABLE = 'simple_pdo_test';

    private Db $db;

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
                'password' => (string)getenv('SIMPLE_PDO_MYSQL_PASSWORD')
            ]
        ]);

        $this->db->query('DROP TABLE IF EXISTS `' . self::TABLE . '`');
        $this->db->query('CREATE TABLE `' . self::TABLE . '` (
            `id` INT UNSIGNED NOT NULL PRIMARY KEY,
            `name` VARCHAR(50) NOT NULL,
            `qty` INT NOT NULL DEFAULT 0,
            `price` DECIMAL(10,2) NOT NULL DEFAULT 0,
            `active` TINYINT(1) NOT NULL DEFAULT 0,
            `meta` JSON NULL
        ) DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci');

        $this->db->insert(self::TABLE, ['id' => 1, 'name' => 'apple', 'qty' => 5, 'price' => '1.25', 'active' => true, 'meta' => '{"color":{"name":"red"},"0":"zero"}']);
        $this->db->insert(self::TABLE, ['id' => 2, 'name' => 'Banana', 'qty' => 7, 'price' => '2.50', 'active' => false, 'meta' => null]);
        $this->db->insert(self::TABLE, ['id' => 3, 'name' => '50%_off!', 'qty' => 0, 'price' => '10.00']);

    }

    protected function tearDown(): void
    {

        if (isset($this->db)) {
            $this->db->query('DROP TABLE IF EXISTS `' . self::TABLE . '`');
        }

    }

    public function testUnableToConnectHidesDetails(): void
    {

        try {
            DbFactory::create(['x' => ['adapter' => 'MySql', 'host' => '127.0.0.1', 'port' => 1, 'database' => 'x', 'user' => 'secret_user', 'password' => 'p']]);
            $this->fail('Expected UnableToConnectException');
        } catch (UnableToConnectException $e) {
            $this->assertSame('Unable to connect to database', $e->getMessage());
        }

    }

    public function testInsertOverwrite(): void
    {

        $this->assertSame(2, $this->db->insert(self::TABLE, ['id' => 1, 'name' => 'apricot', 'qty' => 9], true)); // Updated
        $this->assertSame(['name' => 'apricot', 'qty' => 9], $this->db->row('SELECT name, qty FROM ' . self::TABLE . ' WHERE id = 1'));
        $this->assertSame(1, $this->db->insert(self::TABLE, ['id' => 1, 'name' => 'apricot', 'qty' => 9], true)); // Unchanged
        $this->assertSame(1, $this->db->insert(self::TABLE, ['id' => 4, 'name' => 'date'], true)); // Inserted
        $this->assertSame(4, $this->db->count(self::TABLE));

        $this->expectException(QueryException::class);
        $this->db->insert(self::TABLE, ['id' => 1, 'name' => 'apple']);

    }

    public function testUpdateReturnsMatchedRows(): void
    {
        $this->assertTrue($this->db->update(self::TABLE, ['qty' => 5], ['id' => 1])); // Unchanged
        $this->assertFalse($this->db->update(self::TABLE, ['qty' => 5], ['id' => 99]));
        $this->assertSame(1, $this->db->query('UPDATE `' . self::TABLE . '` SET qty = 5 WHERE id = 1')); // Unchanged, but matched
    }

    public function testMultipleStatementsAreRejected(): void
    {
        $this->expectException(QueryException::class);
        $this->db->query('SELECT 1; DROP TABLE `' . self::TABLE . '`');
    }

    public function testTypes(): void
    {

        $this->assertSame(1, $this->db->single('SELECT active FROM ' . self::TABLE . ' WHERE id = 1'));
        $this->assertSame(1, $this->db->count(self::TABLE, ['active' => true]));
        $this->assertSame(12, $this->db->sum(self::TABLE, 'qty'));
        $this->assertSame(13.75, $this->db->sum(self::TABLE, 'price'));

        $query = $this->db->table(self::TABLE);

        $this->assertSame(3, $query->aggregate(Aggregate::COUNT));
        $this->assertSame('13.75', $query->aggregate(Aggregate::SUM, 'price'));
        $this->assertSame('50%_off!', $query->aggregate(Aggregate::MIN, 'name'));
        $this->assertNull($query->where('id', Operator::EQUALS, 99)->aggregate(Aggregate::SUM, 'price'));

    }

    public function testLikeOperators(): void
    {

        $ids = fn(Operator $operator, string $value): array => array_column(
            $this->db->table(self::TABLE)->select('id')->where('name', $operator, $value)->orderBy(['id'])->get(),
            'id'
        );

        $this->assertSame([2], $ids(Operator::STARTS_WITH, 'B'));
        $this->assertSame([], $ids(Operator::STARTS_WITH, 'b'));
        $this->assertSame([2], $ids(Operator::STARTS_WITH_INSENSITIVE, 'b'));
        $this->assertSame([1, 3], $ids(Operator::DOES_NOT_START_WITH, 'B'));
        $this->assertSame([3], $ids(Operator::HAS, '%_off!'));
        $this->assertSame([], $ids(Operator::HAS, 'a_p'));

        // The escape character does not depend on the SQL mode

        $this->db->query("SET SESSION sql_mode = CONCAT(@@sql_mode, ',NO_BACKSLASH_ESCAPES')");

        $this->assertSame([3], $ids(Operator::ENDS_WITH_INSENSITIVE, '%_OFF!'));

    }

    public function testJson(): void
    {

        $row = $this->db->table(self::TABLE)
            ->select(['id', 'meta->color->name', 'meta->0', 'meta->missing AS missing'])
            ->where('meta->color->name', Operator::EQUALS, 'red')
            ->row();

        $this->assertSame(['id' => 1, 'missing' => null, 'meta' => ['color' => ['name' => 'red'], 0 => 'zero']], $row);

    }

    public function testAliasesAndGroups(): void
    {

        $rows = $this->db->table(self::TABLE)
            ->select(['active AS a', Query::raw('COUNT(*) AS total')])
            ->groupBy(['a'])
            ->orderBy(['-a'])
            ->get();

        $this->assertSame([['a' => 1, 'total' => 1], ['a' => 0, 'total' => 2]], $rows);

        $rows = $this->db->table(self::TABLE)
            ->select('id')
            ->where('qty', Operator::GREATER_THAN, 0)
            ->startGroup('AND')
            ->where('name', Operator::EQUALS, 'apple')
            ->orWhere('price', Operator::IN, '2.50, 3')
            ->endGroup()
            ->orderBy(['id'])
            ->limit(10)
            ->offset(1)
            ->get();

        $this->assertSame([['id' => 2]], $rows);

    }

    public function testTransactionRollback(): void
    {

        $this->db->beginTransaction();
        $this->db->delete(self::TABLE, Db::ALL_ROWS);
        $this->db->rollbackTransaction();

        $this->assertSame(3, $this->db->count(self::TABLE));

    }

}
