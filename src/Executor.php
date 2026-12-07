<?php /** @noinspection PhpPluralMixedCanBeReplacedWithArrayInspection */

declare(strict_types=1);

namespace Bayfront\SimplePdo;

use Bayfront\SimplePdo\Exceptions\QueryException;
use Closure;
use PDO;
use PDOException;
use PDOStatement;
use Stringable;

/**
 * Prepares, binds and executes queries for Db and Query.
 *
 * @internal
 */
final class Executor
{

    /**
     * Prepare and execute a query, binding each parameter with the most applicable type.
     *
     * Integer keys are bound to "?" placeholders (starting at 0),
     * and string keys to named placeholders (with or without a leading ":").
     *
     * @param PDO $pdo
     * @param string $query
     * @param array<mixed> $params
     * @param (Closure(float): void)|null $on_complete Receives the duration in seconds, even if the query fails
     * @return PDOStatement
     * @throws QueryException
     */
    public static function execute(PDO $pdo, string $query, array $params = [], ?Closure $on_complete = null): PDOStatement
    {

        $start = hrtime(true);

        try {

            $stmt = $pdo->prepare($query);

            /*
             * Types are checked inline, as calling a method for each parameter is significantly slower.
             * Strings are checked first, as they are the most common.
             * Booleans are bound as integers, as MySQL has no boolean type.
             */

            foreach ($params as $key => $value) {

                $placeholder = is_int($key) ? $key + 1 : ':' . ltrim($key, ':');

                if (is_string($value)) {
                    $stmt->bindValue($placeholder, $value);
                } else if (is_int($value)) {
                    $stmt->bindValue($placeholder, $value, PDO::PARAM_INT);
                } else if ($value === null) {
                    $stmt->bindValue($placeholder, null, PDO::PARAM_NULL);
                } else if (is_bool($value)) {
                    $stmt->bindValue($placeholder, (int)$value, PDO::PARAM_INT);
                } else if (is_float($value) || $value instanceof Stringable) {
                    $stmt->bindValue($placeholder, (string)$value);
                } else {
                    throw new QueryException('Unable to execute query: invalid value for parameter (' . Identifier::describe((string)$key) . ')');
                }

            }

            $stmt->execute();

            return $stmt;

        } catch (PDOException $e) {

            // The message is not exposed, as it may contain parts of the query or its values
            throw new QueryException('Unable to execute query (SQLSTATE ' . $e->getCode() . ')', 0, $e);

        } finally {

            if ($on_complete !== null) {
                $on_complete((hrtime(true) - $start) / 1e9);
            }

        }

    }

}
