<?php /** @noinspection PhpPluralMixedCanBeReplacedWithArrayInspection */

declare(strict_types=1);

namespace Bayfront\SimplePdo\Adapters;

use Bayfront\SimplePdo\Exceptions\ConfigurationException;
use Bayfront\SimplePdo\Exceptions\UnableToConnectException;
use Bayfront\SimplePdo\Interfaces\AdapterInterface;
use PDO;
use PDOException;
use Pdo\Mysql as PdoMysql;

final class MySql implements AdapterInterface
{

    private const array REQUIRED_CONFIG_KEYS = [
        'host',
        'port',
        'database',
        'user',
        'password'
    ];

    private const array DEFAULT_OPTIONS = [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_PERSISTENT => false,
        PDO::ATTR_EMULATE_PREPARES => false,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PdoMysql::ATTR_FOUND_ROWS => true, // UPDATE returns the number of matched rows, not only changed rows
        PdoMysql::ATTR_MULTI_STATEMENTS => false // Never execute more than one statement per query
    ];

    private const string DEFAULT_CHARSET = 'utf8mb4';

    /**
     * Connect.
     *
     * The optional "charset" configuration key defaults to utf8mb4.
     *
     * The optional "options" configuration key is an array of PDO connection options,
     * which are merged with (and override) the default options.
     *
     * @param array<mixed> $config
     * @return PDO
     * @throws ConfigurationException
     * @throws UnableToConnectException
     */
    public static function connect(array $config): PDO
    {

        foreach (self::REQUIRED_CONFIG_KEYS as $key) { // Check for missing array keys

            if (!array_key_exists($key, $config)) {
                throw new ConfigurationException('Invalid adapter configuration: missing ' . $key);
            }

        }

        $dsn_values = [
            'host' => $config['host'],
            'port' => $config['port'],
            'dbname' => $config['database'],
            'charset' => $config['charset'] ?? self::DEFAULT_CHARSET
        ];

        $dsn = [];

        foreach ($dsn_values as $key => $value) {

            // The DSN cannot escape its separator, so it must not be allowed in a value

            if (!is_scalar($value) || str_contains((string)$value, ';')) {
                throw new ConfigurationException('Invalid adapter configuration: invalid ' . $key);
            }

            $dsn[] = $key . '=' . $value;

        }

        foreach (['user', 'password'] as $key) {

            if (!is_string($config[$key])) {
                throw new ConfigurationException('Invalid adapter configuration: invalid ' . $key);
            }

        }

        $options = $config['options'] ?? [];

        if (!is_array($options)) {
            throw new ConfigurationException('Invalid adapter configuration: invalid options');
        }

        try {
            return new PdoMysql('mysql:' . implode(';', $dsn), $config['user'], $config['password'], $options + self::DEFAULT_OPTIONS);
        } catch (PDOException $e) {
            // The message is not exposed, as it may contain connection details
            throw new UnableToConnectException('Unable to connect to database', 0, $e);
        }

    }

}
