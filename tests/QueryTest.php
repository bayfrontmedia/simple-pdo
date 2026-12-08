<?php

namespace Bayfront\SimplePdo\Tests;

use Bayfront\SimplePdo\Exceptions\QueryException;
use Bayfront\SimplePdo\Query;
use Bayfront\SimplePdo\Raw;
use PDO;
use PDOException;
use PHPUnit\Framework\TestCase;

/**
 * Tests the SQL built by the query builder.
 *
 * SQL is executed using SQLite only where the syntax is shared with MySQL.
 */
final class QueryTest extends TestCase
{

    private PDO $pdo;

    protected function setUp(): void
    {
        $this->pdo = new PDO('sqlite::memory:');
        $this->pdo->exec('CREATE TABLE items (id INTEGER PRIMARY KEY, name TEXT, qty INTEGER, vendor_id INTEGER)');
        $this->pdo->exec('CREATE TABLE vendors (id INTEGER PRIMARY KEY, name TEXT, active INTEGER)');
        $this->pdo->exec("INSERT INTO items VALUES (1, 'apple', 5, 1), (2, 'banana', 0, 1), (3, 'cherry', 12, 2)");
        $this->pdo->exec("INSERT INTO vendors VALUES (1, 'acme', 1), (2, 'globex', 0)");
    }

    protected function tearDown(): void
    {
        Query::setStrictDefault(false);
    }

    private function query(): Query
    {
        return new Query($this->pdo);
    }

    /*
     * Function detection (security)
     */

    public function testSupportedFunctionsAreInjected(): void
    {

        $values = [
            'NOW()',
            'CURDATE()',
            "DATE_FORMAT(NOW(), '%Y-%m-%d')",
            'DATE_SUB(NOW(), INTERVAL 1 DAY)',
            'DATE_ADD(NOW(), INTERVAL -1 DAY)',
            'CAST(qty AS CHAR)',
            'EXTRACT(YEAR FROM created_at)',
            'COUNT(*)',
            'ROUND(price * 1.1)',
            "JSON_EXTRACT(meta, '$.a')",
            "JSON_CONTAINS(tags, '\"a\"')",
            "CONVERT_TZ(NOW(), '+00:00', '-05:00')",
            "MATCH(name) AGAINST('apple' IN BOOLEAN MODE)",
            'TIMESTAMPDIFF(DAY, items.created_at, NOW())',
        ];

        foreach ($values as $value) {
            $query = $this->query()->table('items')->where('created_at', 'eq', $value);
            $this->assertSame('SELECT * FROM items WHERE items.created_at = ' . $value, $query->toSql(), $value);
            $this->assertSame([], $query->getParameters(), $value);
        }

    }

    public function testUnsafeFunctionLikeValuesAreBound(): void
    {

        $values = [
            "LOWER('a') OR 1=1 -- ",
            "NOW() OR 1=1",
            "NOW(); DROP TABLE items",
            "MAX(id) UNION SELECT password FROM users",
            "ROUND(1 + 1)",
            "ROUND((SELECT password FROM users))",
            "ROUND(SELECT password FROM users)",
            "ROUND(SLEEP(5))",
            "ROUND(1) /* comment */",
            "ROUND('a\\' OR 1=1 -- ')",
            "ROUND('it''s')",
            "UNKNOWN_FUNCTION()",
            " NOW()",
            "NOW ()",
            "ROUND(1) # comment",
        ];

        foreach ($values as $value) {
            $query = $this->query()->table('items')->where('name', 'eq', $value);
            $this->assertSame('SELECT * FROM items WHERE items.name = ?', $query->toSql(), $value);
            $this->assertSame([$value], $query->getParameters(), $value);
        }

    }

    public function testStrictModeBindsFunctions(): void
    {

        $query = $this->query()->strict()->table('items')->where('created_at', 'lt', 'NOW()');

        $this->assertTrue($query->isStrict());
        $this->assertSame('SELECT * FROM items WHERE items.created_at < ?', $query->toSql());
        $this->assertSame(['NOW()'], $query->getParameters());

    }

    public function testStrictDefault(): void
    {

        Query::setStrictDefault(true);

        $this->assertTrue($this->query()->isStrict());
        $this->assertFalse($this->query()->strict(false)->isStrict());

    }

    public function testStrictModeValidatesWhereColumns(): void
    {

        // where() and orWhere() already throw QueryException

        foreach (['LOWER(name)', "meta->a' OR 1=1", 'name; DROP TABLE items'] as $column) {

            try {
                $this->query()->strict()->table('items')->orWhere($column, 'eq', 'a');
                $this->fail('Expected QueryException for ' . $column);
            } catch (QueryException) {
                $this->assertTrue(true);
            }

        }

    }

    public function testStrictModeInvalidIdentifiersThrowWhenExecuted(): void
    {

        // These methods do not throw exceptions, so the error is thrown as a PDOException when executed

        $invalid = [
            fn(Query $q) => $q->table('items; DROP TABLE items'),
            fn(Query $q) => $q->table('items')->select(['name, (SELECT 1)']),
            fn(Query $q) => $q->table('items')->select('COUNT(*)'),
            fn(Query $q) => $q->table('items')->orderBy(['name; DROP TABLE items']),
            fn(Query $q) => $q->table('items')->orderBy(['RAND()']),
            fn(Query $q) => $q->table('items')->groupBy(['1 OR 1']),
            fn(Query $q) => $q->table('items')->innerJoin('vendors v ON 1=1 --', 'items.vendor_id', 'v.id'),
            fn(Query $q) => $q->table('items')->leftJoin('vendors', 'items.vendor_id', 'vendors.id', ['1=1 OR vendors.id' => 1]),
        ];

        $execute = [
            'get' => fn(Query $q) => $q->get(),
            'row' => fn(Query $q) => $q->row(),
            'single' => fn(Query $q) => $q->single(),
            'aggregate' => fn(Query $q) => $q->aggregate(Query::AGGREGATE_COUNT),
            'getTotalRows' => fn(Query $q) => $q->getTotalRows(),
            'cursor' => fn(Query $q) => iterator_to_array($q->cursor()),
        ];

        foreach ($invalid as $i => $build) {

            foreach ($execute as $method => $run) {

                $query = $this->query()->strict();

                $build($query); // Does not throw

                $query->toSql(); // Does not throw

                try {
                    $run($query);
                    $this->fail('Expected PDOException for case ' . $i . ' using ' . $method);
                } catch (PDOException $e) {
                    $this->assertStringStartsWith('Unable to build query: invalid', $e->getMessage());
                }

            }

        }

        // Invalid aggregate column or function

        foreach ([[Query::AGGREGATE_COUNT, 'id) FROM users --'], ['COUNT(*) FROM users --', '*']] as [$aggregate, $column]) {

            try {
                $this->query()->strict()->table('items')->aggregate($aggregate, $column);
                $this->fail('Expected PDOException');
            } catch (PDOException $e) {
                $this->assertStringStartsWith('Unable to build query: invalid', $e->getMessage());
            }

        }

    }

    public function testResetClearsInvalidIdentifier(): void
    {
        $query = $this->query()->strict()->table('items')->orderBy(['RAND()']);
        $this->assertCount(3, $query->reset()->table('items')->get());
    }

    public function testNotStrictDoesNotValidateIdentifiers(): void
    {
        $query = $this->query()->table('items')->groupBy(['qty % 2'])->orderBy(['-items.qty']);

        $this->assertSame('SELECT * FROM items GROUP BY qty % 2 ORDER BY items.qty DESC', $query->toSql());
        $this->assertCount(2, $query->get());
    }

    public function testStrictModeAllowsValidIdentifiers(): void
    {

        $query = $this->query()->strict()
            ->table('items AS i')
            ->select(['*', 'v.*', 'name AS item_name', 'meta->a->b', Query::raw('COUNT(*) AS total')])
            ->leftJoin('vendors v', 'i.vendor_id', 'v.id', ['v.active' => 1])
            ->where('meta->a', 'eq', 'x')
            ->groupBy(['i.id', Query::raw('YEAR(created_at)')])
            ->orderBy(['-total', '+item_name', 'v.name']);

        $this->assertSame("SELECT i.*, v.*, i.name AS item_name, i.meta->>'$.a.b', COUNT(*) AS total FROM items AS i"
            . " LEFT JOIN vendors v ON i.vendor_id = v.id AND v.active = ?"
            . " WHERE i.meta->>'$.a' = ?"
            . " GROUP BY i.id, YEAR(created_at)"
            . " ORDER BY total DESC, item_name ASC, v.name ASC", $query->toSql());

        $this->assertSame([1, 'x'], $query->getParameters());

    }

    public function testExceptionMessagesAreSanitized(): void
    {

        try {
            $this->query()->table('items')->where('name', '<script>', 'x');
            $this->fail('Expected QueryException');
        } catch (QueryException $e) {
            $this->assertStringNotContainsString('<', $e->getMessage());
        }

    }

    /*
     * Raw
     */

    public function testRaw(): void
    {

        $raw = Query::raw('NOW()');

        $this->assertInstanceOf(Raw::class, $raw);
        $this->assertSame('NOW()', $raw->sql);
        $this->assertSame('NOW()', (string)$raw);

        $query = $this->query()->table('items')
            ->select(['id', Query::raw('UPPER(name) AS upper_name')])
            ->where('created_at', 'lt', Query::raw('NOW() - INTERVAL 1 DAY'))
            ->where('name', 'has', Query::raw("CONCAT('%', 'a', '%')"))
            ->where('id', 'in', Query::raw('SELECT item_id FROM orders'))
            ->orderBy([Query::raw('FIELD(id, 3, 1, 2)'), Query::raw('upper_name DESC')]);

        $this->assertSame("SELECT items.id, UPPER(name) AS upper_name FROM items"
            . " WHERE items.created_at < NOW() - INTERVAL 1 DAY"
            . " AND BINARY items.name LIKE CONCAT('%', 'a', '%')"
            . " AND items.id IN (SELECT item_id FROM orders)"
            . " ORDER BY FIELD(id, 3, 1, 2), upper_name DESC", $query->toSql());

        $this->assertSame([], $query->getParameters());

    }

    public function testRawIsInjectedInStrictMode(): void
    {
        $query = $this->query()->strict()->table('items')->where('created_at', 'lt', Query::raw('NOW()'));
        $this->assertSame('SELECT * FROM items WHERE items.created_at < NOW()', $query->toSql());
    }

    /*
     * Operators
     */

    public function testInWithArrayAndString(): void
    {

        $query = $this->query()->table('items')
            ->where('id', 'in', [1, 2])
            ->where('name', '!in', 'a,b,c');

        $this->assertSame('SELECT * FROM items WHERE items.id IN (?,?) AND items.name NOT IN (?,?,?)', $query->toSql());
        $this->assertSame([1, 2, 'a', 'b', 'c'], $query->getParameters());

        $this->assertEquals([1, 3], array_column($this->query()->table('items')->select('id')->where('id', 'in', [1, 3])->get(), 'id'));

    }

    public function testInWithEmptyArrayThrows(): void
    {
        $this->expectException(QueryException::class);
        $this->query()->table('items')->where('id', 'in', []);
    }

    public function testNullOperatorsAcceptBooleans(): void
    {

        $query = $this->query()->table('items')
            ->where('a', 'null', true)
            ->where('b', 'null', false)
            ->where('c', '!null', true)
            ->where('d', '!null', false)
            ->where('e', 'null', 'true')
            ->where('f', '!null', Query::VALUE_FALSE);

        $this->assertSame('SELECT * FROM items WHERE items.a IS NULL AND items.b IS NOT NULL AND items.c IS NOT NULL'
            . ' AND items.d IS NULL AND items.e IS NULL AND items.f IS NULL', $query->toSql());

    }

    public function testNullOperatorWithInvalidValueThrows(): void
    {
        $this->expectException(QueryException::class);
        $this->query()->table('items')->where('a', 'null', 'maybe');
    }

    public function testInvalidOperatorThrows(): void
    {
        $this->expectException(QueryException::class);
        $this->query()->table('items')->where('a', 'like', 'x');
    }

    public function testLikeOperators(): void
    {

        $query = $this->query()->table('items')
            ->where('a', 'sw', 'x')
            ->where('b', '!isw', 'x')
            ->where('c', 'ew', 'x')
            ->orWhere('d', 'ihas', 'x');

        $this->assertSame('SELECT * FROM items WHERE BINARY items.a LIKE ? AND items.b NOT LIKE ?'
            . ' AND BINARY items.c LIKE ? OR items.d LIKE ?', $query->toSql());
        $this->assertSame(['x%', 'x%', '%x', '%x%'], $query->getParameters());

    }

    public function testComparisonOperators(): void
    {

        $query = $this->query()->table('items')
            ->where('a', 'eq', 1)
            ->where('b', '!eq', 2)
            ->where('c', 'lt', 3)
            ->where('d', 'gt', 4)
            ->where('e', 'le', 5)
            ->where('f', 'ge', 6)
            ->where('g', 'eq', '');

        $this->assertSame("SELECT * FROM items WHERE items.a = ? AND items.b != ? AND items.c < ? AND items.d > ?"
            . " AND items.e <= ? AND items.f >= ? AND items.g = ''", $query->toSql());
        $this->assertSame([1, 2, 3, 4, 5, 6], $query->getParameters());

    }

    /*
     * Groups
     */

    public function testGroups(): void
    {

        $query = $this->query()->table('items')
            ->startGroup('AND')
            ->startGroup('AND')
            ->where('a', 'eq', 1)
            ->orWhere('b', 'eq', 2)
            ->endGroup()
            ->startGroup('OR')
            ->where('c', 'eq', 3)
            ->endGroup()
            ->endGroup();

        $this->assertSame('SELECT * FROM items WHERE ((items.a = ? OR items.b = ?) OR (items.c = ?))', $query->toSql());

    }

    public function testInvalidGroupConditionThrows(): void
    {
        $this->expectException(QueryException::class);
        $this->query()->table('items')->startGroup('XOR');
    }

    /*
     * Joins
     */

    public function testJoinConditionsAndParameterOrder(): void
    {

        $query = $this->query()->table('items')
            ->select(['name', 'vendors.name AS vendor'])
            ->where('qty', 'gt', 0)
            ->rightJoin('vendors', 'items.vendor_id', 'vendors.id', ['vendors.name' => ['acme', 'globex']])
            ->innerJoin('vendors', 'items.vendor_id', 'vendors.id', ['vendors.active' => true, 'vendors.deleted_at' => null, 'vendors.created_at' => Query::raw('NOW()')]);

        $this->assertSame('SELECT items.name, vendors.name AS vendor FROM items'
            . ' INNER JOIN vendors ON items.vendor_id = vendors.id AND vendors.active = ? AND vendors.deleted_at IS NULL AND vendors.created_at = NOW()'
            . ' RIGHT JOIN vendors ON items.vendor_id = vendors.id AND vendors.name IN (?,?)'
            . ' WHERE items.qty > ?', $query->toSql());

        $this->assertSame([1, 'acme', 'globex', 0], $query->getParameters());

    }

    public function testJoinIsExecuted(): void
    {

        $rows = $this->query()->table('items')
            ->select(['name', 'vendors.name AS vendor'])
            ->innerJoin('vendors', 'items.vendor_id', 'vendors.id', ['vendors.active' => 1])
            ->where('qty', 'gt', 0)
            ->get();

        $this->assertSame([['name' => 'apple', 'vendor' => 'acme']], $rows);

    }

    public function testJoinWithEmptyArrayMatchesNoRows(): void
    {

        $query = $this->query()->table('items')->select('name')->innerJoin('vendors', 'items.vendor_id', 'vendors.id', ['vendors.id' => []]);

        $this->assertSame('SELECT items.name FROM items INNER JOIN vendors ON items.vendor_id = vendors.id AND 0 = 1', $query->toSql());
        $this->assertSame([], $query->getParameters());
        $this->assertSame([], $query->get());

    }

    /*
     * Aliases and columns
     */

    public function testTableAlias(): void
    {
        $this->assertSame('SELECT i.name FROM items i WHERE i.id = ?', $this->query()->table('items i')->select('name')->where('id', 'eq', 1)->toSql());
        $this->assertSame('SELECT i.name FROM items AS i', $this->query()->table('items AS i')->select('name')->toSql());
    }

    public function testOrderByAliasIsNotPrefixedInStrictMode(): void
    {

        $query = $this->query()->strict()->table('items')->select(['name AS n', 'qty quantity'])->orderBy(['-n', 'quantity', 'id']);

        $this->assertSame('SELECT items.name AS n, items.qty quantity FROM items ORDER BY n DESC, quantity ASC, items.id ASC', $query->toSql());
        $this->assertSame(['cherry', 'banana', 'apple'], array_column($query->get(), 'n'));

    }

    public function testOrderByAliasIsPrefixedWhenNotStrict(): void
    {

        // As in v5.4.5, so an alias which shadows a column (vendors.name AS name) still sorts by the column

        $query = $this->query()->table('items')->select(['vendors.name AS name'])->orderBy(['name']);

        $this->assertSame('SELECT vendors.name AS name FROM items ORDER BY items.name ASC', $query->toSql());

    }

    public function testInvalidValuesThrow(): void
    {

        $invalid = [
            ['sw', null], ['!has', null], ['in', null], ['!in', null],
            ['eq', [1]], ['gt', []], ['has', ['a']],
            ['eq', new \stdClass()], ['in', new \stdClass()],
        ];

        foreach ($invalid as [$operator, $value]) {

            try {
                $this->query()->table('items')->where('name', $operator, $value);
                $this->fail('Expected QueryException for ' . $operator);
            } catch (QueryException) {
                $this->assertTrue(true);
            }

        }

        // Valid values

        $stringable = new class {
            public function __toString(): string
            {
                return 'x';
            }
        };

        $query = $this->query()->table('items')
            ->where('a', 'eq', null)
            ->where('b', 'has', $stringable)
            ->where('c', 'in', [1, 2])
            ->where('d', 'eq', Query::raw('NOW()'));

        $this->assertSame("SELECT * FROM items WHERE items.a = '' AND BINARY items.b LIKE ? AND items.c IN (?,?) AND items.d = NOW()", $query->toSql());

    }

    public function testJsonConditionWithTable(): void
    {
        $this->assertSame("SELECT * FROM items WHERE items.meta->>'$.a.b' = ? ORDER BY items.meta->>'$.c' DESC",
            $this->query()->table('items')->where('meta->a->b', 'eq', 'x')->orderBy(['-meta->c'])->toSql());
    }

    public function testJsonResultFormatting(): void
    {

        $this->pdo->exec('CREATE TABLE docs (id INTEGER PRIMARY KEY, meta TEXT)');
        $this->pdo->exec('INSERT INTO docs VALUES (1, \'{"a": {"b": "x"}, "c": "y"}\')');

        // SQLite supports the same ->> syntax as MySQL

        $this->assertEquals([['id' => 1, 'meta' => ['a' => ['b' => 'x'], 'c' => 'y']]],
            $this->query()->table('docs')->select(['id', 'meta->a->b', 'meta->c'])->get());

        $this->assertEquals(['meta' => ['c' => 'y']], $this->query()->table('docs')->select('meta->c')->row());

        $this->assertEquals([['meta' => ['c' => 'y']]], iterator_to_array($this->query()->table('docs')->select('meta->c')->cursor()));

        // Aliased and raw JSON columns are returned as-is

        $this->assertEquals(['c' => 'y', 'raw' => 'x'],
            $this->query()->table('docs')->select(['meta->c AS c', Query::raw("meta->>'$.a.b' AS raw")])->row());

        // Formatting is cleared by reset()

        $query = $this->query()->table('docs')->select('meta->c');
        $query->reset()->table('docs')->select(['id']);

        $this->assertEquals([['id' => 1]], $query->get());

    }

    public function testSelectAllByDefault(): void
    {
        $this->assertSame('SELECT * FROM items', $this->query()->table('items')->toSql());
        $this->assertCount(3, $this->query()->table('items')->get());
    }

    /*
     * Execution and information
     */

    public function testExecution(): void
    {

        // assertEquals is used as PHP 8.0 returns SQLite integers as strings

        $query = $this->query()->table('items')->select(['id', 'name'])->where('qty', 'gt', 0)->orderBy(['id']);

        $this->assertEquals([['id' => 1, 'name' => 'apple'], ['id' => 3, 'name' => 'cherry']], $query->get());
        $this->assertEquals(['id' => 1, 'name' => 'apple'], $query->row());
        $this->assertEquals(1, $query->single());
        $this->assertSame(2.0, $query->aggregate(Query::AGGREGATE_COUNT));
        $this->assertSame(17.0, $query->aggregate(Query::AGGREGATE_SUM, 'qty'));
        $this->assertFalse($this->query()->table('items')->where('id', 'eq', 99)->row());

    }

    public function testCursor(): void
    {

        $cursor = $this->query()->table('items')->select('name')->orderBy(['id'])->cursor();

        $names = [];

        foreach ($cursor as $row) {
            $names[] = $row['name'];
        }

        $this->assertSame(['apple', 'banana', 'cherry'], $names);

    }

    public function testOnExecute(): void
    {

        $durations = [];

        $query = new Query($this->pdo, function (float $duration) use (&$durations): void {
            $durations[] = $duration;
        });

        $query->table('items')->get();
        $query->row();
        $query->single();
        $query->aggregate(Query::AGGREGATE_COUNT);
        iterator_to_array($query->cursor());

        $this->assertCount(5, $durations);

        foreach ($durations as $duration) {
            $this->assertGreaterThanOrEqual(0, $duration);
        }

    }

    public function testReset(): void
    {

        $query = $this->query()->strict()->table('items i')->select('name AS n')->where('id', 'eq', 1)
            ->innerJoin('vendors', 'i.vendor_id', 'vendors.id', ['vendors.active' => 1])->orderBy(['n'])->limit(1);

        $query->reset();

        $this->assertSame('SELECT *', $query->toSql());
        $this->assertSame([], $query->getParameters());
        $this->assertTrue($query->isStrict());

        $this->assertSame('SELECT * FROM vendors ORDER BY vendors.n ASC', $query->table('vendors')->orderBy(['n'])->toSql());

    }

    public function testParameterTypes(): void
    {

        $this->pdo->exec('CREATE TABLE untyped (id INTEGER PRIMARY KEY, v)'); // No column affinity
        $this->pdo->exec("INSERT INTO untyped VALUES (1, 1), (2, '1'), (3, NULL)");

        // Not strict: all parameters are bound as strings

        $this->assertEquals([['id' => 2]], $this->query()->table('untyped')->select('id')->where('v', 'eq', 1)->get());
        $this->assertEquals([['id' => 2]], $this->query()->table('untyped')->select('id')->where('v', 'eq', true)->get());

        // Strict: integers and booleans are bound as integers

        $this->assertEquals([['id' => 1]], $this->query()->strict()->table('untyped')->select('id')->where('v', 'eq', 1)->get());
        $this->assertEquals([['id' => 1]], $this->query()->strict()->table('untyped')->select('id')->where('v', 'eq', true)->get());
        $this->assertEquals([['id' => 2]], $this->query()->strict()->table('untyped')->select('id')->where('v', 'eq', '1')->get());
        $this->assertEquals([['id' => 1], ['id' => 2]], $this->query()->strict()->table('untyped')->select('id')->where('v', 'in', [1, '1'])->orderBy(['id'])->get());

    }

    public function testToSqlWithParameters(): void
    {

        $query = $this->query()->table('items')->where('name', 'eq', "it's")->where('id', 'in', [1, 2])->where('qty', 'eq', '12:30');

        $this->assertSame("SELECT * FROM items WHERE items.name = 'it''s' AND items.id IN (1,2) AND items.qty = '12:30'", $query->toSql(true));

    }

    public function testDeprecatedMethods(): void
    {

        $query = $this->query()->table('items')->where('id', 'eq', 1);

        $this->assertSame($query->toSql(), $query->getLastQuery());
        $this->assertSame($query->getParameters(), $query->getLastParameters());
        $this->assertSame(3, $this->query()->table('items')->getTotalRows());

    }

}
