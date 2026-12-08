<?php

namespace Bayfront\SimplePdo\Tests;

use Bayfront\SimplePdo\DbFactory;
use Bayfront\SimplePdo\Exceptions\ConfigurationException;
use PHPUnit\Framework\TestCase;
use stdClass;

final class FactoryTest extends TestCase
{

    public function testCustomAdapter(): void
    {

        $db = DbFactory::create([
            'primary' => ['adapter' => SqliteAdapter::class],
            'secondary' => ['adapter' => SqliteAdapter::class]
        ]);

        $this->assertSame('primary', $db->getCurrentConnectionName());
        $this->assertTrue($db->connectionExists('secondary'));
        $this->assertEquals(1, $db->single('SELECT 1'));

    }

    public function testInvalidAdapters(): void
    {

        foreach ([null, '', 'Missing', stdClass::class, 'Bayfront\SimplePdo\Missing'] as $adapter) {

            try {
                DbFactory::create(['db' => ['adapter' => $adapter]]);
                $this->fail('Expected ConfigurationException');
            } catch (ConfigurationException) {
                $this->assertTrue(true);
            }

        }

    }

    public function testNoDatabase(): void
    {
        $this->expectException(ConfigurationException::class);
        DbFactory::create([]);
    }

    public function testMySqlMissingKeys(): void
    {
        $this->expectException(ConfigurationException::class);
        DbFactory::create(['db' => ['adapter' => 'MySql', 'host' => 'localhost']]);
    }

    public function testMySqlInvalidCharset(): void
    {

        $this->expectException(ConfigurationException::class);

        DbFactory::create(['db' => [
            'adapter' => 'MySql',
            'host' => 'localhost',
            'port' => 3306,
            'database' => 'test',
            'user' => 'test',
            'password' => 'test',
            'charset' => 'utf8mb4;unix_socket=/tmp/x'
        ]]);

    }

}
