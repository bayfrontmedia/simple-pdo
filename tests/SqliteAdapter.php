<?php

declare(strict_types=1);

namespace Bayfront\SimplePdo\Tests;

use Bayfront\SimplePdo\Interfaces\AdapterInterface;
use PDO;

/**
 * A custom adapter used to test DbFactory.
 */
final class SqliteAdapter implements AdapterInterface
{

    public static function connect(array $config): PDO
    {
        return new PDO('sqlite::memory:');
    }

}
