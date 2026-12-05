<?php

declare(strict_types=1);

namespace Bayfront\SimplePdo\Adapters;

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
        PDO::ATTR_PERSISTENT => false,
        PDO::ATTR_EMULATE_PREPARES => false,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC
    ];

    private const DEFAULT_CHARSET = 'utf8mb4';

    /**
     * Connect.
     *
     * The optional "charset" configuration key defaults to utf8mb4.
     *
     * @param array $config
     * @return PDO
     * @throws ConfigurationException
     * @throws UnableToConnectException
     */
    public static function connect(array $config): PDO
    {

        foreach (self::$required_config_keys as $key) { // Check for missing array keys

            if (!array_key_exists($key, $config)) {
                throw new ConfigurationException('Invalid adapter configuration');
            }

        }

        $dsn_values = [
            'host' => $config['host'],
            'port' => $config['port'],
            'dbname' => $config['database'],
            'charset' => $config['charset'] ?? self::DEFAULT_CHARSET
        ];

        $dsn = 'mysql:';

        foreach ($dsn_values as $key => $value) {

            // The DSN cannot escape its separator, so it must not be allowed in a value

            if (!is_scalar($value) || str_contains((string)$value, ';')) {
                throw new ConfigurationException('Invalid adapter configuration: invalid ' . $key);
            }

            $dsn .= $key . '=' . $value . ';';

        }

        $dsn = rtrim($dsn, ';');

        $options = self::$default_options;

        if (isset($config['options'])) {

            foreach ($config['options'] as $k => $v) {
                $options[$k] = $v;
            }

        }

        try {
            return new PDO($dsn, $config['user'], $config['password'], $options);
        } catch (PDOException $e) {
            // The message is not exposed, as it may contain connection details
            throw new UnableToConnectException('Unable to connect to database', 0, $e);
        }

    }

}
