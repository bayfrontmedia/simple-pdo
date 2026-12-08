<?php

namespace Bayfront\SimplePdo;

use Bayfront\SimplePdo\Exceptions\ConfigurationException;
use Bayfront\SimplePdo\Exceptions\InvalidDatabaseException;
use Bayfront\SimplePdo\Exceptions\UnableToConnectException;
use Bayfront\SimplePdo\Interfaces\AdapterInterface;

class DbFactory
{

    /**
     * Returns the class name of an adapter, or null if invalid.
     *
     * The adapter can be the name of an included adapter (e.g. "MySql"),
     * or the fully qualified class name of a custom adapter which implements AdapterInterface.
     *
     * @param mixed $adapter
     * @return class-string<AdapterInterface>|null
     */
    private static function getAdapter(mixed $adapter): ?string
    {

        if (!is_string($adapter) || $adapter === '') {
            return null;
        }

        if (class_exists('Bayfront\\SimplePdo\\Adapters\\' . $adapter)) { // Included adapter
            $adapter = 'Bayfront\\SimplePdo\\Adapters\\' . $adapter;
        } else if (!class_exists($adapter) || !is_subclass_of($adapter, AdapterInterface::class)) {
            return null;
        }

        /** @var class-string<AdapterInterface> $adapter */
        return $adapter;

    }

    /**
     * Create Simple PDO instance from configuration array.
     *
     * The adapter of each connection can be the name of an included adapter (e.g. "MySql"),
     * or the fully qualified class name of a custom adapter which implements AdapterInterface.
     *
     * @param array $array
     * @return Db
     * @throws ConfigurationException
     * @throws InvalidDatabaseException
     * @throws UnableToConnectException
     */
    public static function create(array $array): Db
    {

        $connections = [];

        $current_db_name = null;

        foreach ($array as $name => $db_config) {

            // Check valid adapter

            $adapter = self::getAdapter($db_config['adapter'] ?? null);

            if ($adapter === null) {

                throw new ConfigurationException('Invalid database configuration (' . $name . '): adapter not specified or does not exist');

            }

            if ($current_db_name === null) { // First listed connection

                $current_db_name = $name;

                // Create connection

                $pdo = $adapter::connect($db_config);

                // Create Db instance

                $db = new Db($pdo, $name);

            } else { // If not default database

                // Create connection

                $connections[$name] = $adapter::connect($db_config);

            }

        }

        if (!isset($db)) { // If no databases were listed
            throw new ConfigurationException('Invalid database configuration: no database specified');
        }

        foreach ($connections as $name => $pdo) {
            $db->addConnection($pdo, $name); // Add all additional connections
        }

        return $db;

    }

}