<?php

declare(strict_types=1);

namespace Bayfront\SimplePdo\Tests;

use Bayfront\SimplePdo\Aggregate;
use Bayfront\SimplePdo\Condition;
use Bayfront\SimplePdo\Exceptions\QueryException;
use Bayfront\SimplePdo\Operator;
use Bayfront\SimplePdo\Query;
use Closure;
use PDO;
use PHPUnit\Framework\TestCase;

final class QueryTest extends TestCase
{

    private function getQuery(?Closure $on_execute = null): Query
    {

        $pdo = new PDO('sqlite::memory:');
        $pdo->exec('CREATE TABLE items (id INTEGER PRIMARY KEY, name TEXT, price REAL, meta TEXT)');
        $pdo->exec("INSERT INTO items VALUES (1, 'apple', 1.5, '{\"color\":{\"name\":\"red\"},\"size\":3,\"0\":\"zero\"}')");
        $pdo->exec("INSERT INTO items VALUES (2, 'Banana', 2.5, '{\"color\":{\"name\":\"yellow\"}}')");
        $pdo->exec("INSERT INTO items VALUES (3, '50%_off!', 10, NULL)");

        return new Query($pdo, $on_execute);

    }

    /**
     * @param list<Closure(): mixed> $callbacks
     */
    private function assertAllThrow(array $callbacks): void
    {

        foreach ($callbacks as $i => $callback) {

            try {
                $callback();
                $this->fail('Expected QueryException for callback ' . $i);
            } catch (QueryException) {
                $this->addToAssertionCount(1);
            }

        }

    }

    public function testSelectDefaultsToAllColumns(): void
    {

        $query = $this->getQuery()->table('items');

        $this->assertSame('SELECT * FROM `items`', $query->toSql());
        $this->assertCount(3, $query->get());

    }

    public function testSelectQuotesAndAliasesColumns(): void
    {

        $query = $this->getQuery()->table('items')->select(['id', 'name AS n', 'price p']);

        $this->assertSame('SELECT `items`.`id`, `items`.`name` AS `n`, `items`.`price` AS `p` FROM `items`', $query->toSql());
        $this->assertSame(['id' => 1, 'n' => 'apple', 'p' => 1.5], $query->where('id', Operator::EQUALS, 1)->row());

    }

    public function testWhereBindsValues(): void
    {

        $query = $this->getQuery()->table('items')
            ->where('price', Operator::GREATER_THAN, '2')
            ->orWhere('name', 'eq', "x' OR '1'='1");

        $this->assertSame('SELECT * FROM `items` WHERE `items`.`price` > ? OR `items`.`name` = ?', $query->toSql());
        $this->assertSame(['2', "x' OR '1'='1"], $query->getParameters());

    }

    public function testOperatorsAcceptEnumsAndStrings(): void
    {

        $enum = $this->getQuery()->table('items')->where('id', Operator::NOT_IN, [1])->toSql();
        $string = $this->getQuery()->table('items')->where('id', '!in', [1])->toSql();

        $this->assertSame($enum, $string);

    }

    public function testGroups(): void
    {

        $query = $this->getQuery()->table('items')
            ->where('id', Operator::GREATER_THAN, 0)
            ->startGroup(Condition::OR)
            ->where('price', Operator::LESS_THAN, 5)
            ->where('id', Operator::LESS_THAN, 10)
            ->endGroup();

        $this->assertSame(
            'SELECT * FROM `items` WHERE `items`.`id` > ? OR (`items`.`price` < ? AND `items`.`id` < ?)',
            $query->toSql()
        );

        $this->assertSame(
            $query->toSql(),
            $this->getQuery()->table('items')
                ->where('id', Operator::GREATER_THAN, 0)
                ->startGroup('OR')
                ->where('price', Operator::LESS_THAN, 5)
                ->where('id', Operator::LESS_THAN, 10)
                ->endGroup()
                ->toSql()
        );

    }

    public function testGroupAsFirstItemOfGroup(): void
    {

        $query = $this->getQuery()->table('items')
            ->startGroup(Condition::AND)
            ->startGroup(Condition::OR)
            ->where('price', Operator::LESS_THAN, 5)
            ->where('id', Operator::LESS_THAN, 10)
            ->endGroup()
            ->orWhere('name', Operator::EQUALS, 'apple')
            ->endGroup();

        $this->assertSame(
            'SELECT * FROM `items` WHERE ((`items`.`price` < ? AND `items`.`id` < ?) OR `items`.`name` = ?)',
            $query->toSql()
        );

        $this->assertCount(2, $query->get());

    }

    public function testInvalidGroupsThrow(): void
    {

        $this->assertAllThrow([
            fn() => $this->getQuery()->table('items')->startGroup('XOR'),
            fn() => $this->getQuery()->table('items')->endGroup(),
            fn() => $this->getQuery()->table('items')->startGroup(Condition::AND)->endGroup(),
            fn() => $this->getQuery()->table('items')->where('id', Operator::EQUALS, 1)->endGroup(),
            fn() => $this->getQuery()->table('items')->startGroup(Condition::AND)->where('id', Operator::EQUALS, 1)->toSql(),
            fn() => $this->getQuery()->table('items')->startGroup(Condition::AND)->where('id', Operator::EQUALS, 1)->get(),
        ]);

    }

    public function testNullOperators(): void
    {

        $query = $this->getQuery()->table('items')
            ->where('meta', Operator::NULL, Query::VALUE_TRUE)
            ->where('name', Operator::NOT_NULL, false)
            ->where('id', Operator::EQUALS, null)
            ->where('id', Operator::DOES_NOT_EQUAL, null);

        $this->assertSame(
            'SELECT * FROM `items` WHERE `items`.`meta` IS NULL AND `items`.`name` IS NULL AND `items`.`id` IS NULL AND `items`.`id` IS NOT NULL',
            $query->toSql()
        );
        $this->assertSame([], $query->getParameters());

        $this->expectException(QueryException::class);
        $this->getQuery()->table('items')->where('id', Operator::NULL, 'maybe');

    }

    public function testInOperator(): void
    {

        $query = $this->getQuery()->table('items')
            ->where('id', Operator::IN, '1, 2,,')
            ->where('name', Operator::NOT_IN, ['a,b', ' c']);

        $this->assertSame(
            'SELECT * FROM `items` WHERE `items`.`id` IN (?,?) AND `items`.`name` NOT IN (?,?)',
            $query->toSql()
        );
        $this->assertSame(['1', '2', 'a,b', ' c'], $query->getParameters());
        $this->assertCount(2, $query->get());

        $this->assertSame([3], $this->getQuery()->table('items')->where('id', Operator::IN, 3)->getParameters());

    }

    public function testEmptyInValuesThrow(): void
    {

        $this->assertAllThrow([
            fn() => $this->getQuery()->table('items')->where('id', Operator::IN, []),
            fn() => $this->getQuery()->table('items')->where('id', Operator::IN, ''),
            fn() => $this->getQuery()->table('items')->where('id', Operator::IN, ' , '),
            fn() => $this->getQuery()->table('items')->where('id', Operator::IN, [[1]]),
        ]);

    }

    public function testLikeOperatorsRejectNull(): void
    {

        $this->assertAllThrow([
            fn() => $this->getQuery()->table('items')->where('name', Operator::HAS, null),
            fn() => $this->getQuery()->table('items')->where('name', 'isw', null),
            fn() => $this->getQuery()->table('items')->orWhere('name', '!ew', null),
        ]);

    }

    public function testLikeOperatorsEscapeWildcards(): void
    {

        $query = $this->getQuery()->table('items')
            ->where('name', Operator::HAS_INSENSITIVE, '50%_off!');

        $this->assertSame("SELECT * FROM `items` WHERE `items`.`name` LIKE ? ESCAPE '!'", $query->toSql());
        $this->assertSame(['%50!%!_off!!%'], $query->getParameters());
        $this->assertSame([3], array_column($query->get(), 'id'));

        $this->assertSame([], $this->getQuery()->table('items')->where('name', Operator::STARTS_WITH_INSENSITIVE, 'a_p')->get());

        $query = $this->getQuery()->table('items')
            ->where('name', Operator::STARTS_WITH, 'a')
            ->where('name', Operator::DOES_NOT_END_WITH, 'b');

        $this->assertSame(
            "SELECT * FROM `items` WHERE CAST(`items`.`name` AS BINARY) LIKE ? ESCAPE '!' AND CAST(`items`.`name` AS BINARY) NOT LIKE ? ESCAPE '!'",
            $query->toSql()
        );
        $this->assertSame(['a%', '%b'], $query->getParameters());

    }

    public function testRawIsOptIn(): void
    {

        $query = $this->getQuery()->table('items')
            ->where('name', Operator::EQUALS, Query::raw('LOWER(`name`)'))
            ->where(Query::raw('LOWER(name)'), Operator::STARTS_WITH, Query::raw("'a%'"))
            ->where('id', Operator::IN, Query::raw('SELECT 1'));

        $this->assertSame(
            "SELECT * FROM `items` WHERE `items`.`name` = LOWER(`name`) AND CAST(LOWER(name) AS BINARY) LIKE 'a%' AND `items`.`id` IN (SELECT 1)",
            $query->toSql()
        );
        $this->assertSame([], $query->getParameters());

        // A string which merely looks like a function is bound as a value

        $query = $this->getQuery()->table('items')->where('name', Operator::EQUALS, 'NOW() OR 1=1');

        $this->assertSame('SELECT * FROM `items` WHERE `items`.`name` = ?', $query->toSql());
        $this->assertSame("SELECT * FROM `items` WHERE `items`.`name` = 'NOW() OR 1=1'", $query->toSql(true));
        $this->assertSame(['NOW() OR 1=1'], $query->getParameters());

    }

    public function testInvalidOperatorThrows(): void
    {
        $this->expectException(QueryException::class);
        $this->getQuery()->table('items')->where('id', 'eq; DROP TABLE items', 1);
    }

    public function testExceptionMessagesAreSanitized(): void
    {

        try {
            $this->getQuery()->table('items')->where('<script>alert(1)</script>' . str_repeat('a', 100), Operator::EQUALS, 1);
            $this->fail('Expected QueryException');
        } catch (QueryException $e) {
            $this->assertStringNotContainsString('<', $e->getMessage());
            $this->assertLessThan(150, strlen($e->getMessage()));
        }

    }

    public function testInvalidIdentifiersThrow(): void
    {

        $this->assertAllThrow([
            fn() => $this->getQuery()->table('items; DROP TABLE items'),
            fn() => $this->getQuery()->table('items')->select('id, (SELECT 1)'),
            fn() => $this->getQuery()->table('items')->select('id AS x`'),
            fn() => $this->getQuery()->table('items')->select("meta->a') OR 1=1 --"),
            fn() => $this->getQuery()->table('items')->where('id = 1 OR id', Operator::EQUALS, 1),
            fn() => $this->getQuery()->table('items')->where('LOWER(name)', Operator::EQUALS, 'a'),
            fn() => $this->getQuery()->table('items')->groupBy(['id; DROP TABLE items']),
            fn() => $this->getQuery()->table('items')->orderBy(['-name, (SELECT 1)']),
            fn() => $this->getQuery()->table('items')->leftJoin('other', 'items.id', 'other.id OR 1=1'),
            fn() => $this->getQuery()->table('items')->aggregate(Aggregate::SUM, 'id) FROM items; --'),
            fn() => $this->getQuery()->table('items')->aggregate('SUM(id) FROM items; --'),
        ]);

    }

    public function testWildcardIsOnlyAllowedInSelect(): void
    {

        $this->assertSame('SELECT `items`.* FROM `items`', $this->getQuery()->table('items')->select('*')->toSql());

        $this->assertAllThrow([
            fn() => $this->getQuery()->table('items')->where('*', Operator::EQUALS, 1),
            fn() => $this->getQuery()->table('items')->where('items.*', Operator::EQUALS, 1),
            fn() => $this->getQuery()->table('items')->orderBy(['*']),
            fn() => $this->getQuery()->table('items')->groupBy(['*']),
        ]);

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
            $query->toSql()
        );

        $this->assertSame(['Banana', 'apple'], array_column($query->get(), 'name'));

        $this->assertSame(
            'SELECT * FROM `items` ORDER BY RAND()',
            $this->getQuery()->table('items')->orderByRand()->toSql()
        );

        $this->assertSame('SELECT * FROM `items` LIMIT 0', $this->getQuery()->table('items')->limit(0)->toSql());

    }

    public function testAliasesCanBeUsedToOrderAndGroup(): void
    {

        $query = $this->getQuery()->table('items')
            ->select(['name AS n', 'meta->size AS size'])
            ->groupBy(['n', 'size'])
            ->orderBy(['-n', 'size', 'meta->size']);

        $this->assertSame(
            "SELECT `items`.`name` AS `n`, `items`.`meta`->>'$.\"size\"' AS `size` FROM `items` GROUP BY `n`, `size` ORDER BY `n` DESC, `size` ASC, `items`.`meta`->>'$.\"size\"' ASC",
            $query->toSql()
        );

        $this->assertSame(['apple', 'Banana', '50%_off!'], array_column($query->get(), 'n'));

        // Aliases cannot be used in WHERE, so the column is qualified

        $this->assertSame(
            'SELECT `items`.`name` AS `n` FROM `items` WHERE `items`.`n` = ?',
            $this->getQuery()->table('items')->select('name AS n')->where('n', Operator::EQUALS, 'a')->toSql()
        );

    }

    public function testInvalidLimitAndOffsetThrow(): void
    {

        $this->assertAllThrow([
            fn() => $this->getQuery()->table('items')->limit(-1),
            fn() => $this->getQuery()->table('items')->offset(-1),
            fn() => $this->getQuery()->table('items')->offset(5)->toSql(),
        ]);

    }

    public function testJoinsKeepOrder(): void
    {

        $query = $this->getQuery()->table('items AS i')
            ->leftJoin('vendors v', 'i.vendor_id', 'v.id')
            ->innerJoin('types', 'i.type_id', 'types.id')
            ->rightJoin('sizes', 'i.size_id', 'sizes.id')
            ->distinct()
            ->select('id');

        $this->assertSame(
            'SELECT DISTINCT `i`.`id` FROM `items` AS `i` LEFT JOIN `vendors` AS `v` ON `i`.`vendor_id` = `v`.`id` INNER JOIN `types` ON `i`.`type_id` = `types`.`id` RIGHT JOIN `sizes` ON `i`.`size_id` = `sizes`.`id`',
            $query->toSql()
        );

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
            ->where('name', Operator::EQUALS, 'apple');

        $this->assertSame(
            'SELECT `i`.`id` FROM `items` AS `i` LEFT JOIN `vendors` AS `v` ON `i`.`vendor_id` = `v`.`id` AND `v`.`deleted_at` IS NULL AND `v`.`tenant_id` = ? AND `v`.`status` IN (?,?) WHERE `i`.`name` = ?',
            $query->toSql()
        );

        $this->assertSame([5, 'active', 'pending', 'apple'], $query->getParameters()); // Join parameters come first

    }

    public function testInvalidJoinConditionsThrowWithoutModifyingQuery(): void
    {

        $query = $this->getQuery()->table('items');

        $this->assertAllThrow([
            fn() => $query->leftJoin('vendors', 'items.vendor_id', 'vendors.id', ['vendors.tenant_id = 1 OR 1' => 1]),
            fn() => $query->leftJoin('vendors', 'items.vendor_id', 'vendors.id', ['vendors.a' => 1, 'vendors.b' => []]),
            fn() => $query->leftJoin('vendors', 'items.vendor_id', 'vendors.id', ['vendors.a' => 1, 'vendors.b' => [[1]]]),
        ]);

        $this->assertSame('SELECT * FROM `items`', $query->toSql());
        $this->assertSame([], $query->getParameters());

    }

    public function testJsonColumnsAreNested(): void
    {

        // SQLite supports the same ->> syntax as MySQL

        $row = $this->getQuery()->table('items')
            ->select(['id', 'meta->color->name', 'meta->size', 'meta->0'])
            ->where('id', Operator::EQUALS, 1)
            ->row();

        $this->assertEquals(['id' => 1, 'meta' => ['color' => ['name' => 'red'], 'size' => 3, 0 => 'zero']], $row);

        $query = $this->getQuery()->table('items')
            ->select(['id', 'meta->size'])
            ->where('meta->color->name', Operator::EQUALS, 'yellow');

        $this->assertSame(
            "SELECT `items`.`id`, `items`.`meta`->>'$.\"size\"' AS `items.meta->size` FROM `items` WHERE `items`.`meta`->>'$.\"color\".\"name\"' = ?",
            $query->toSql()
        );
        $this->assertSame([['id' => 2, 'meta' => ['size' => null]]], $query->get());
        $this->assertSame([['id' => 2, 'meta' => ['size' => null]]], iterator_to_array($query->cursor(), false));

        $row = $this->getQuery()->table('items')
            ->select('meta->size AS size')
            ->where('id', Operator::EQUALS, 1)
            ->row();

        $this->assertEquals(['size' => 3], $row);

        // When the whole JSON column is also selected, its value is kept and the key keeps its label

        $row = $this->getQuery()->table('items')
            ->select(['meta', 'meta->size'])
            ->where('id', Operator::EQUALS, 1)
            ->row();

        $this->assertEquals(['meta' => '{"color":{"name":"red"},"size":3,"0":"zero"}', 'meta->size' => 3], $row);

        $row = $this->getQuery()->table('items')
            ->select(['meta', 'meta->size'])
            ->where('id', Operator::EQUALS, 3)
            ->row();

        $this->assertSame(['meta' => null, 'meta->size' => null], $row);

        // JSON columns of different tables with the same name are returned under the table and column name

        $query = $this->getQuery()->table('items i')
            ->innerJoin('items j', 'i.id', 'j.id')
            ->select(['i.id', 'meta->size'])
            ->select('j.meta->color->name')
            ->where('i.id', Operator::EQUALS, 1);

        $this->assertEquals([['id' => 1, 'i.meta' => ['size' => 3], 'j.meta' => ['color' => ['name' => 'red']]]], $query->get());

        $this->assertAllThrow([
            fn() => $this->getQuery()->table('items')->select('meta->a-b'),
            fn() => $this->getQuery()->table('items')->where('meta->', Operator::EQUALS, 1),
        ]);

    }

    public function testAggregate(): void
    {

        $query = $this->getQuery()->table('items')->orderBy(['name'])->limit(1);

        $this->assertSame(3, $query->aggregate(Aggregate::COUNT));
        $this->assertSame(14.0, $query->aggregate(Aggregate::SUM, 'price'));
        $this->assertSame(10.0, $query->aggregate('MAX', 'price'));
        $this->assertSame('apple', $query->aggregate(Aggregate::MAX, 'name'));
        $this->assertSame(3, $query->aggregate(Aggregate::COUNT_DISTINCT, 'name'));
        $this->assertEqualsWithDelta(4.667, $query->aggregate(Aggregate::AVG, 'price'), 0.001);
        $this->assertNull($query->where('id', Operator::EQUALS, 99)->aggregate(Aggregate::SUM, 'price'));

        $this->assertAllThrow([
            fn() => $this->getQuery()->table('items')->aggregate(Aggregate::SUM),
            fn() => $this->getQuery()->table('items')->aggregate(Aggregate::COUNT_DISTINCT),
            fn() => $this->getQuery()->table('items')->groupBy(['name'])->aggregate(Aggregate::COUNT),
            fn() => $this->getQuery()->table('items')->distinct()->aggregate(Aggregate::COUNT, 'name'),
        ]);

    }

    public function testSingleRowAndCursor(): void
    {

        $query = $this->getQuery()->table('items')->select('name')->orderBy(['id']);

        $this->assertSame('apple', $query->single());
        $this->assertSame(['name' => 'apple'], $query->row());
        $this->assertSame(['apple', 'Banana', '50%_off!'], array_column(iterator_to_array($query->cursor(), false), 'name'));

        $this->assertFalse($query->where('name', Operator::EQUALS, 'none')->row());

    }

    public function testToSqlSkipsQuotedText(): void
    {

        $query = $this->getQuery()->table('items')
            ->select(Query::raw("'a?b', 'it''s ?', \"c?\""))
            ->where('id', Operator::EQUALS, 1);

        $this->assertSame("SELECT 'a?b', 'it''s ?', \"c?\" FROM `items` WHERE `items`.`id` = 1", $query->toSql(true));

    }

    public function testTableIsRequired(): void
    {

        $this->assertAllThrow([
            fn() => $this->getQuery()->toSql(),
            fn() => $this->getQuery()->get(),
            fn() => $this->getQuery()->select('id')->row(),
            fn() => $this->getQuery()->aggregate(Aggregate::COUNT),
            fn() => $this->getQuery()->table('items')->reset()->single(),
        ]);

    }

    public function testQueryErrorsAreWrapped(): void
    {

        $this->expectException(QueryException::class);
        $this->getQuery()->table('missing')->get();

    }

    public function testFetchErrorsAreWrappedAndStatementsReleased(): void
    {

        $pdo = new PDO('sqlite::memory:');
        $pdo->exec('CREATE TABLE items (id INTEGER PRIMARY KEY, name TEXT)');
        $pdo->setAttribute(PDO::ATTR_STATEMENT_CLASS, [FailingFetchStatement::class]);

        $query = new Query($pdo)->table('items');

        FailingFetchStatement::$closed = 0;

        $this->assertAllThrow([
            fn() => $query->get(),
            fn() => $query->row(),
            fn() => $query->single(),
            fn() => $query->aggregate(Aggregate::COUNT),
            fn() => iterator_to_array($query->cursor()),
        ]);

        $this->assertSame(5, FailingFetchStatement::$closed);

    }

    public function testCursorReleasesStatementWhenStoppedEarly(): void
    {

        $query = $this->getQuery()->table('items')->orderBy(['id']);

        foreach ($query->cursor() as $row) {
            $this->assertSame(1, $row['id']);
            break;
        }

        // The released connection can execute the next query
        $this->assertSame(3, $query->aggregate(Aggregate::COUNT));

    }

    public function testExecuteCallbackReceivesDuration(): void
    {

        $durations = [];

        $query = $this->getQuery(function (float $duration) use (&$durations): void {
            $durations[] = $duration;
        })->table('items');

        $query->get();
        $query->aggregate(Aggregate::COUNT);

        try {
            $query->reset()->table('missing')->get();
        } catch (QueryException) {
        }

        $this->assertCount(3, $durations);

    }

    public function testResetAndClone(): void
    {

        $query = $this->getQuery()->table('items')->where('id', Operator::EQUALS, 1);

        $clone = clone $query;
        $clone->where('name', Operator::EQUALS, 'a');

        $this->assertCount(1, $query->getParameters());
        $this->assertCount(2, $clone->getParameters());

        $query->select('name AS n')->distinct()->groupBy(['n'])->orderBy(['n'])->limit(1)->offset(1)->startGroup(Condition::AND);
        $query->reset();

        $this->assertSame([], $query->getParameters());
        $this->assertSame('SELECT * FROM `items`', $query->table('items')->toSql());

    }

}
