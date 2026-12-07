<?php /** @noinspection PhpPluralMixedCanBeReplacedWithArrayInspection */

declare(strict_types=1);

namespace Bayfront\SimplePdo;

use Bayfront\SimplePdo\Exceptions\ConfigurationException;
use Bayfront\SimplePdo\Exceptions\InvalidDatabaseException;
use Bayfront\SimplePdo\Exceptions\UnableToConnectException;
use Bayfront\SimplePdo\Interfaces\AdapterInterface;

final class DbFactory
{

    private const string ADAPTER_NAMESPACE = 'Bayfront\SimplePdo\Adapters\\';

    /**
     * Resolve the class name of an adapter.
     *
     * The adapter can be the name of an included adapter (such as "MySql"),
     * or the fully qualified class name of a custom adapter.
     *
     * @param mixed $adapter
     * @return class-string<AdapterInterface>|null
     */
    private static function resolveAdapter(mixed $adapter): ?string
    {

        if (!is_string($adapter) || !preg_match('/^\\\\?[A-Za-z_][A-Za-z0-9_]*(\\\\[A-Za-z_][A-Za-z0-9_]*)*\z/', $adapter)) {
            return null;
        }

        $class = str_contains($adapter, '\\') ? ltrim($adapter, '\\') : self::ADAPTER_NAMESPACE . $adapter;

        return is_subclass_of($class, AdapterInterface::class) ? $class : null;

    }

    /**
     * Create Simple PDO instance from configuration array.
     *
     * The first listed connection will be the current database.
     *
     * @param array<mixed> $array Connection name => adapter configuration
     * @return Db
     * @throws ConfigurationException
     * @throws InvalidDatabaseException
     * @throws UnableToConnectException
     */
    public static function create(array $array): Db
    {

        $db = null;

        foreach ($array as $name => $db_config) {

            $name = (string)$name;

            if (!is_array($db_config) || ($adapter = self::resolveAdapter($db_config['adapter'] ?? null)) === null) {
                throw new ConfigurationException('Invalid database configuration (' . Identifier::describe($name) . '): adapter not specified or does not exist');
            }

            $pdo = $adapter::connect($db_config);

            if ($db === null) { // First listed connection
                $db = new Db($pdo, $name);
            } else {
                $db->addConnection($pdo, $name);
            }

        }

        if ($db === null) { // If no databases were listed
            throw new ConfigurationException('Invalid database configuration: no database specified');
        }

        return $db;

    }

}
