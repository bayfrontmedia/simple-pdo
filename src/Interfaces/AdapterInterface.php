<?php /** @noinspection PhpPluralMixedCanBeReplacedWithArrayInspection */

declare(strict_types=1);

namespace Bayfront\SimplePdo\Interfaces;

use Bayfront\SimplePdo\Exceptions\ConfigurationException;
use Bayfront\SimplePdo\Exceptions\UnableToConnectException;
use PDO;

interface AdapterInterface
{

    /**
     * Connect to database.
     *
     * @param array<mixed> $config
     * @return PDO
     * @throws ConfigurationException
     * @throws UnableToConnectException
     */
    public static function connect(array $config): PDO;

}
