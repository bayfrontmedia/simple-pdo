<?php

namespace Bayfront\SimplePdo\Adapters;

use Bayfront\ArrayHelpers\Arr;
use Bayfront\SimplePdo\Exceptions\ConfigurationException;
use Bayfront\SimplePdo\Exceptions\UnableToConnectException;
use Bayfront\SimplePdo\Interfaces\AdapterInterface;
use PDO;
use PDOException;

class MySql implements AdapterInterface
{

    private static array $required_config_keys = [
        'host',
        'port',
        'database',
        'user',
        'password'
    ];

    private static array $default_options = [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_PERSISTENT => false
    ];

    /**
     * Connect.
     *
     * Required configuration keys: host, port, database, user and password.
     * Optional configuration keys: charset (e.g. utf8mb4) and options (array of PDO attributes).
     *
     * @param array $config
     * @return PDO
     * @throws ConfigurationException
     * @throws UnableToConnectException
     */
    public static function connect(array $config): PDO
    {

        if (Arr::isMissing(Arr::dot($config), self::$required_config_keys)) { // Check for missing array keys
            throw new ConfigurationException('Invalid adapter configuration');
        }

        $dsn = 'mysql:host=' . $config['host'] . ';port=' . $config['port'] . ';dbname=' . $config['database'];

        if (isset($config['charset'])) { // Optional

            if (!is_string($config['charset']) || preg_match('/^[A-Za-z0-9_]+$/', $config['charset']) !== 1) {
                throw new ConfigurationException('Invalid adapter configuration: invalid charset');
            }

            $dsn .= ';charset=' . $config['charset'];

        }

        $options = self::$default_options;

        if (isset($config['options'])) {

            foreach ($config['options'] as $k => $v) {
                $options[$k] = $v;
            }


        }

        try {
            return new PDO($dsn, $config['user'], $config['password'], $options);
        } catch (PDOException $e) {
            throw new UnableToConnectException($e->getMessage(), 0, $e);
        }

    }

}