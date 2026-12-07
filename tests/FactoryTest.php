<?php

declare(strict_types=1);

namespace Bayfront\SimplePdo\Tests;

use Bayfront\SimplePdo\Adapters\MySql;
use Bayfront\SimplePdo\DbFactory;
use Bayfront\SimplePdo\Exceptions\ConfigurationException;
use Bayfront\SimplePdo\Exceptions\QueryException;
use Bayfront\SimplePdo\Identifier;
use PHPUnit\Framework\TestCase;

final class FactoryTest extends TestCase
{

    private const array MYSQL_CONFIG = [
        'host' => 'localhost',
        'port' => 3306,
        'database' => 'db',
        'user' => 'u',
        'password' => 'p'
    ];

    public function testEmptyConfigurationThrows(): void
    {
        $this->expectException(ConfigurationException::class);
        DbFactory::create([]);
    }

    public function testInvalidAdaptersThrow(): void
    {

        foreach (['', 'Missing', '..\\..\\Foo', 'Db', 'Adapters\\MySql', '\\Bayfront\\SimplePdo\\Db', 'stdClass', null, 1] as $adapter) {

            try {
                DbFactory::create(['one' => ['adapter' => $adapter]]);
                $this->fail('Expected ConfigurationException');
            } catch (ConfigurationException) {
                $this->addToAssertionCount(1);
            }

        }

        try {
            DbFactory::create(['<b>one</b>' => ['adapter' => 'Missing']]);
            $this->fail('Expected ConfigurationException');
        } catch (ConfigurationException $e) {
            $this->assertStringContainsString('(?b>one??b>)', $e->getMessage());
        }

        $this->expectException(ConfigurationException::class);
        DbFactory::create(['one' => 'MySql']);

    }

    public function testCustomAdapters(): void
    {

        $db = DbFactory::create([
            'one' => ['adapter' => SqliteAdapter::class],
            'two' => ['adapter' => '\\' . SqliteAdapter::class]
        ]);

        $this->assertSame(['one', 'two'], $db->getConnectionNames());
        $this->assertSame('one', $db->getCurrentConnectionName());
        $this->assertSame(1, $db->single('SELECT 1'));

    }

    public function testMySqlRequiresConfigKeys(): void
    {

        foreach (array_keys(self::MYSQL_CONFIG) as $key) {

            $config = self::MYSQL_CONFIG;
            unset($config[$key]);

            try {
                MySql::connect($config);
                $this->fail('Expected ConfigurationException');
            } catch (ConfigurationException $e) {
                $this->assertSame('Invalid adapter configuration: missing ' . $key, $e->getMessage());
            }

        }

    }

    public function testMySqlRejectsInvalidValues(): void
    {

        $invalid = [
            'host' => 'x;unix_socket=/tmp/evil',
            'port' => 'x;unix_socket=/tmp/evil',
            'database' => 'x;unix_socket=/tmp/evil',
            'charset' => 'x;unix_socket=/tmp/evil',
            'user' => ['u'],
            'password' => null,
            'options' => 'none'
        ];

        foreach ($invalid as $key => $value) {

            try {
                MySql::connect(array_merge(self::MYSQL_CONFIG, [$key => $value]));
                $this->fail('Expected ConfigurationException for ' . $key);
            } catch (ConfigurationException $e) {
                $this->assertStringContainsString('invalid', $e->getMessage());
            }

        }

    }

    public function testIdentifierQuoting(): void
    {

        $this->assertSame('`a`', Identifier::quote('a'));
        $this->assertSame('`a`.`b_1$`', Identifier::quote('a.b_1$'));
        $this->assertSame('`a`.`b`.`c`', Identifier::quote('a.b.c'));
        $this->assertSame('`a`.*', Identifier::quote('a.*', true));
        $this->assertSame('`a`.`b`.*', Identifier::quote('a.b.*', true));
        $this->assertSame('*', Identifier::quote('*', true));
        $this->assertSame('`a`', Identifier::quote('a', true));
        $this->assertSame('`a` AS `b`', Identifier::quoteWithAlias('a as b'));
        $this->assertSame('`a`', Identifier::quoteWithAlias(' a '));

        foreach (['', 'a b', 'a`b', 'a.', '1a', "a\n", 'a.*', '*', 'a-b'] as $invalid) {

            try {
                Identifier::quote($invalid);
                $this->fail('Expected QueryException for: ' . $invalid);
            } catch (QueryException) {
                $this->addToAssertionCount(1);
            }

        }

        foreach (['', '*.a', 'a.*.b', '**', 'a.**', '.*', 'a.*.', "a.*\n", 'a..b'] as $invalid) {

            try {
                Identifier::quote($invalid, true);
                $this->fail('Expected QueryException for wildcard: ' . $invalid);
            } catch (QueryException) {
                $this->addToAssertionCount(1);
            }

        }

    }

    public function testDescribe(): void
    {
        $this->assertSame('a.b->c', Identifier::describe('a.b->c'));
        $this->assertSame('?script>?? ?x?', Identifier::describe("<script>\"` 'x'"));
        $this->assertSame(str_repeat('a', 64) . '...', Identifier::describe(str_repeat('a', 100)));
    }

}
