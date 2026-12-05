<?php

declare(strict_types=1);

namespace Bayfront\SimplePdo;

use Bayfront\SimplePdo\Exceptions\ConfigurationException;
use Bayfront\SimplePdo\Exceptions\InvalidDatabaseException;
use Bayfront\SimplePdo\Exceptions\UnableToConnectException;
use Bayfront\SimplePdo\Interfaces\AdapterInterface;

class DbFactory
{

    /**
     * Create Simple PDO instance from configuration array.
     *
     * The first listed connection will be the current database.
     *
     * @param array $array
     * @return Db
     * @throws ConfigurationException
     * @throws InvalidDatabaseException
     * @throws UnableToConnectException
     */
    public static function create(array $array): Db
    {

        $db = null;

        foreach ($array as $name => $db_config) {

            // Check valid adapter

            $adapter = 'Bayfront\SimplePdo\Adapters\\' . ($db_config['adapter'] ?? '');

            if (!isset($db_config['adapter'])
                || !preg_match('/^[A-Za-z_][A-Za-z0-9_]*\z/', (string)$db_config['adapter'])
                || !is_subclass_of($adapter, AdapterInterface::class)) {

                throw new ConfigurationException('Invalid database configuration (' . $name . '): adapter not specified or does not exist');

            }

            /** @var AdapterInterface $adapter */

            $pdo = $adapter::connect($db_config);

            if ($db === null) { // First listed connection

                $db = new Db($pdo, (string)$name);

            } else {

                $db->addConnection($pdo, (string)$name);

            }

        }

        if ($db === null) { // If no databases were listed
            throw new ConfigurationException('Invalid database configuration: no database specified');
        }

        return $db;

    }

}
