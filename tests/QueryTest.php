<?php

declare(strict_types=1);

namespace Bayfront\SimplePdo\Tests;

use Bayfront\SimplePdo\Exceptions\QueryException;
use Bayfront\SimplePdo\Query;
use PDO;
use PHPUnit\Framework\TestCase;

class QueryTest extends TestCase
{

    private function getQuery(): Query
    {

        $pdo = new PDO('sqlite::memory:');
        $pdo->exec('CREATE TABLE items (id INTEGER PRIMARY KEY, name TEXT, price REAL, meta TEXT)');
        $pdo->exec("INSERT INTO items VALUES (1, 'apple', 1.5, '{\"color\":{\"name\":\"red\"},\"size\":3}')");
        $pdo->exec("INSERT INTO items VALUES (2, 'Banana', 2.5, '{\"color\":{\"name\":\"yellow\"}}')");
        $pdo->exec("INSERT INTO items VALUES (3, '50%_off', 10, NULL)");

        return new Query($pdo);

    }

    public function testSelectDefaultsToAllColumns(): void
    {

        $query = $this->getQuery()->table('items');

        $this->assertSame('SELECT * FROM `items`', $query->getLastQuery());
        $this->assertCount(3, $query->get());

    }

    public function testSelectQuotesAndAliasesColumns(): void
    {

        $query = $this->getQuery()->table('items')->select(['id', 'name AS n', 'price p']);

        $this->assertSame('SELECT `items`.`id`, `items`.`name` AS `n`, `items`.`price` AS `p` FROM `items`', $query->getLastQuery());
        $this->assertSame(['id' => 1, 'n' => 'apple', 'p' => 1.5], $query->where('id', Query::OPERATOR_EQUALS, 1)->row());

    }

    public function testWhereBindsValues(): void
    {

        $query = $this->getQuery()->table('items')
            ->where('price', Query::OPERATOR_GREATER_THAN, '2')
            ->orWhere('name', Query::OPERATOR_EQUALS, "x' OR '1'='1");

        $this->assertSame('SELECT * FROM `items` WHERE `items`.`price` > ? OR `items`.`name` = ?', $query->getLastQuery());
        $this->assertSame(['2', "x' OR '1'='1"], $query->getLastParameters());

    }

    public function testGroups(): void
    {

        $query = $this->getQuery()->table('items')
            ->where('id', Query::OPERATOR_GREATER_THAN, 0)
            ->startGroup(Query::CONDITION_OR)
            ->where('price', Query::OPERATOR_LESS_THAN, 5)
            ->where('id', Query::OPERATOR_LESS_THAN, 10)
            ->endGroup();

        $this->assertSame(
            'SELECT * FROM `items` WHERE `items`.`id` > ? OR (`items`.`price` < ? AND `items`.`id` < ?)',
            $query->getLastQuery()
        );

    }

    public function testNullOperators(): void
    {

        $query = $this->getQuery()->table('items')
            ->where('meta', Query::OPERATOR_NULL, Query::VALUE_TRUE)
            ->where('name', Query::OPERATOR_NOT_NULL, false)
            ->where('id', Query::OPERATOR_EQUALS, null)
            ->where('id', Query::OPERATOR_DOES_NOT_EQUAL, null);

        $this->assertSame(
            'SELECT * FROM `items` WHERE `items`.`meta` IS NULL AND `items`.`name` IS NULL AND `items`.`id` IS NULL AND `items`.`id` IS NOT NULL',
            $query->getLastQuery()
        );
        $this->assertSame([], $query->getLastParameters());

        $this->expectException(QueryException::class);
        $this->getQuery()->table('items')->where('id', Query::OPERATOR_NULL, 'maybe');

    }

    public function testInOperator(): void
    {

        $query = $this->getQuery()->table('items')
            ->where('id', Query::OPERATOR_IN, '1,2')
            ->where('name', Query::OPERATOR_NOT_IN, ['a,b', 'c']);

        $this->assertSame(
            'SELECT * FROM `items` WHERE `items`.`id` IN (?,?) AND `items`.`name` NOT IN (?,?)',
            $query->getLastQuery()
        );
        $this->assertSame(['1', '2', 'a,b', 'c'], $query->getLastParameters());

    }

    public function testEmptyInArrayThrows(): void
    {
        $this->expectException(QueryException::class);
        $this->getQuery()->table('items')->where('id', Query::OPERATOR_IN, []);
    }

    public function testLikeOperatorsEscapeWildcards(): void
    {

        $query = $this->getQuery()->table('items')
            ->where('name', Query::OPERATOR_HAS_INSENSITIVE, '50%_');

        $this->assertSame('SELECT * FROM `items` WHERE `items`.`name` LIKE ?', $query->getLastQuery());
        $this->assertSame(['%50\%\_%'], $query->getLastParameters());

        $query = $this->getQuery()->table('items')
            ->where('name', Query::OPERATOR_STARTS_WITH, 'a')
            ->where('name', Query::OPERATOR_DOES_NOT_END_WITH, 'b');

        $this->assertSame(
            'SELECT * FROM `items` WHERE BINARY `items`.`name` LIKE ? AND BINARY `items`.`name` NOT LIKE ?',
            $query->getLastQuery()
        );
        $this->assertSame(['a%', '%b'], $query->getLastParameters());

    }

    public function testRawIsOptIn(): void
    {

        $query = $this->getQuery()->table('items')
            ->where('name', Query::OPERATOR_EQUALS, Query::raw('LOWER(`name`)'))
            ->where(Query::raw('LOWER(name)'), Query::OPERATOR_STARTS_WITH, Query::raw("'a%'"))
            ->where('id', Query::OPERATOR_IN, Query::raw('SELECT 1'));

        $this->assertSame(
            "SELECT * FROM `items` WHERE `items`.`name` = LOWER(`name`) AND BINARY LOWER(name) LIKE 'a%' AND `items`.`id` IN (SELECT 1)",
            $query->getLastQuery()
        );
        $this->assertSame([], $query->getLastParameters());

        // A string which merely looks like a function is bound as a value

        $query = $this->getQuery()->table('items')->where('name', Query::OPERATOR_EQUALS, 'NOW() OR 1=1');

        $this->assertSame('SELECT * FROM `items` WHERE `items`.`name` = ?', $query->getLastQuery());
        $this->assertSame("SELECT * FROM `items` WHERE `items`.`name` = 'NOW() OR 1=1'", $query->getLastQuery(true));
        $this->assertSame(['NOW() OR 1=1'], $query->getLastParameters());

    }

    public function testInvalidOperatorThrows(): void
    {
        $this->expectException(QueryException::class);
        $this->getQuery()->table('items')->where('id', 'eq; DROP TABLE items', 1);
    }

    public function testInvalidIdentifiersThrow(): void
    {

        $callbacks = [
            fn() => $this->getQuery()->table('items; DROP TABLE items'),
            fn() => $this->getQuery()->table('items')->select('id, (SELECT 1)'),
            fn() => $this->getQuery()->table('items')->select('id AS x`'),
            fn() => $this->getQuery()->table('items')->select("meta->a') OR 1=1 --"),
            fn() => $this->getQuery()->table('items')->where('id = 1 OR id', Query::OPERATOR_EQUALS, 1),
            fn() => $this->getQuery()->table('items')->where('LOWER(name)', Query::OPERATOR_EQUALS, 'a'),
            fn() => $this->getQuery()->table('items')->groupBy(['id; DROP TABLE items']),
            fn() => $this->getQuery()->table('items')->orderBy(['-name, (SELECT 1)']),
            fn() => $this->getQuery()->table('items')->leftJoin('other', 'items.id', 'other.id OR 1=1'),
            fn() => $this->getQuery()->table('items')->aggregate(Query::AGGREGATE_SUM, 'id) FROM items; --'),
            fn() => $this->getQuery()->table('items')->aggregate('SUM(id) FROM items; --'),
        ];

        foreach ($callbacks as $callback) {

            try {
                $callback();
                $this->fail('Expected QueryException');
            } catch (QueryException) {
                $this->addToAssertionCount(1);
            }

        }

    }

    public function testOrderGroupLimitOffset(): void
    {

        $query = $this->getQuery()->table('items')
            ->select(['name', 'price'])
            ->groupBy(['name', 'price'])
            ->orderBy(['-price', '+name', ' id'])
            ->limit(2)
            ->offset(1);

        $this->assertSame(
            'SELECT `items`.`name`, `items`.`price` FROM `items` GROUP BY `items`.`name`, `items`.`price` ORDER BY `items`.`price` DESC, `items`.`name` ASC, `items`.`id` ASC LIMIT 2 OFFSET 1',
            $query->getLastQuery()
        );

        $this->assertSame(
            'SELECT * FROM `items` ORDER BY RAND()',
            $this->getQuery()->table('items')->orderByRand()->getLastQuery()
        );

    }

    public function testJoinsKeepOrder(): void
    {

        $query = $this->getQuery()->table('items AS i')
            ->leftJoin('vendors v', 'i.vendor_id', 'v.id')
            ->innerJoin('types', 'i.type_id', 'types.id')
            ->select('id');

        $this->assertSame(
            'SELECT `i`.`id` FROM `items` AS `i` LEFT JOIN `vendors` AS `v` ON `i`.`vendor_id` = `v`.`id` INNER JOIN `types` ON `i`.`type_id` = `types`.`id`',
            $query->getLastQuery()
        );

    }

    public function testGroupAsFirstItemOfGroup(): void
    {

        $query = $this->getQuery()->table('items')
            ->startGroup(Query::CONDITION_AND)
            ->startGroup(Query::CONDITION_OR)
            ->where('price', Query::OPERATOR_LESS_THAN, 5)
            ->where('id', Query::OPERATOR_LESS_THAN, 10)
            ->endGroup()
            ->orWhere('name', Query::OPERATOR_EQUALS, 'apple')
            ->endGroup();

        $this->assertSame(
            'SELECT * FROM `items` WHERE ((`items`.`price` < ? AND `items`.`id` < ?) OR `items`.`name` = ?)',
            $query->getLastQuery()
        );

        $this->assertCount(2, $query->get());

    }

    public function testJoinConditionsAreBound(): void
    {

        $query = $this->getQuery()->table('items AS i')
            ->leftJoin('vendors v', 'i.vendor_id', 'v.id', [
                'v.deleted_at' => null,
                'v.tenant_id' => 5,
                'v.status' => ['active', 'pending']
            ])
            ->select('id')
            ->where('name', Query::OPERATOR_EQUALS, 'apple');

        $this->assertSame(
            'SELECT `i`.`id` FROM `items` AS `i` LEFT JOIN `vendors` AS `v` ON `i`.`vendor_id` = `v`.`id` AND `v`.`deleted_at` IS NULL AND `v`.`tenant_id` = ? AND `v`.`status` IN (?,?) WHERE `i`.`name` = ?',
            $query->getLastQuery()
        );

        $this->assertSame([5, 'active', 'pending', 'apple'], $query->getLastParameters()); // Join parameters come first

    }

    public function testInvalidJoinConditionThrows(): void
    {

        $this->expectException(QueryException::class);

        $this->getQuery()->table('items')->leftJoin('vendors', 'items.vendor_id', 'vendors.id', [
            'vendors.tenant_id = 1 OR 1' => 1
        ]);

    }

    public function testJsonColumnsAreNested(): void
    {

        // SQLite supports the same ->> syntax as MySQL

        $row = $this->getQuery()->table('items')
            ->select(['id', 'meta->color->name', 'meta->size'])
            ->where('id', Query::OPERATOR_EQUALS, 1)
            ->row();

        $this->assertEquals(['id' => 1, 'meta' => ['color' => ['name' => 'red'], 'size' => 3]], $row);

        $rows = $this->getQuery()->table('items')
            ->select(['id', 'meta->size'])
            ->where('meta->color->name', Query::OPERATOR_EQUALS, 'yellow')
            ->get();

        $this->assertSame([['id' => 2, 'meta' => ['size' => null]]], $rows);

        $row = $this->getQuery()->table('items')
            ->select('meta->size AS size')
            ->where('id', Query::OPERATOR_EQUALS, 1)
            ->row();

        $this->assertEquals(['size' => 3], $row);

    }

    public function testAggregate(): void
    {

        $query = $this->getQuery()->table('items')->orderBy(['name'])->limit(1);

        $this->assertSame(3.0, $query->aggregate(Query::AGGREGATE_COUNT));
        $this->assertSame(14.0, $query->aggregate(Query::AGGREGATE_SUM, 'price'));
        $this->assertSame(10.0, $query->aggregate(Query::AGGREGATE_MAX, 'price'));
        $this->assertSame(3.0, $query->aggregate(Query::AGGREGATE_COUNT_DISTINCT, 'name'));
        $this->assertSame(4.67, $query->aggregate(Query::AGGREGATE_AVG, 'price'));

    }

    public function testSingleRowAndCursor(): void
    {

        $query = $this->getQuery()->table('items')->select('name')->orderBy(['id']);

        $this->assertSame('apple', $query->single());
        $this->assertSame(['name' => 'apple'], $query->row());
        $this->assertSame(['apple', 'Banana', '50%_off'], array_column(iterator_to_array($query->cursor(), false), 'name'));

        $this->assertFalse($query->where('name', Query::OPERATOR_EQUALS, 'none')->row());

    }

    public function testResetAndClone(): void
    {

        $query = $this->getQuery()->table('items')->where('id', Query::OPERATOR_EQUALS, 1);

        $clone = clone $query;
        $clone->where('name', Query::OPERATOR_EQUALS, 'a');

        $this->assertCount(1, $query->getLastParameters());
        $this->assertCount(2, $clone->getLastParameters());

        $query->reset();

        $this->assertSame([], $query->getLastParameters());
        $this->assertSame('SELECT *', $query->getLastQuery());

    }

}
