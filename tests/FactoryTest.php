<?php

declare(strict_types=1);

namespace Bayfront\SimplePdo\Tests;

use Bayfront\SimplePdo\Adapters\MySql;
use Bayfront\SimplePdo\DbFactory;
use Bayfront\SimplePdo\Exceptions\ConfigurationException;
use Bayfront\SimplePdo\Exceptions\QueryException;
use Bayfront\SimplePdo\Identifier;
use PHPUnit\Framework\TestCase;

class FactoryTest extends TestCase
{

    public function testEmptyConfigurationThrows(): void
    {
        $this->expectException(ConfigurationException::class);
        DbFactory::create([]);
    }

    public function testInvalidAdaptersThrow(): void
    {

        foreach (['', 'Missing', '..\\..\\Foo', 'Db', 'Adapters\\MySql', null] as $adapter) {

            try {
                DbFactory::create(['one' => ['adapter' => $adapter]]);
                $this->fail('Expected ConfigurationException');
            } catch (ConfigurationException) {
                $this->addToAssertionCount(1);
            }

        }

        $this->expectException(ConfigurationException::class);
        DbFactory::create(['one' => []]);

    }

    public function testMySqlRequiresConfigKeys(): void
    {
        $this->expectException(ConfigurationException::class);
        MySql::connect(['host' => 'localhost']);
    }

    public function testMySqlRejectsDsnInjection(): void
    {

        $config = ['host' => 'localhost', 'port' => 3306, 'database' => 'db', 'user' => 'u', 'password' => 'p'];

        foreach (['host', 'port', 'database', 'charset'] as $key) {

            try {
                MySql::connect(array_merge($config, [$key => 'x;unix_socket=/tmp/evil']));
                $this->fail('Expected ConfigurationException');
            } catch (ConfigurationException) {
                $this->addToAssertionCount(1);
            }

        }

    }

    public function testIdentifierQuoting(): void
    {

        $this->assertSame('`a`', Identifier::quote('a'));
        $this->assertSame('`a`.`b_1$`', Identifier::quote('a.b_1$'));
        $this->assertSame('`a`.*', Identifier::quote('a.*', true));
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

    }

}
