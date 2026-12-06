<?php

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

            foreach ($params as $key => $value) {

                [$value, $type] = self::normalize($key, $value);

                $stmt->bindValue(is_int($key) ? $key + 1 : ':' . ltrim($key, ':'), $value, $type);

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

    /**
     * Returns a value to be bound, and its PDO parameter type.
     *
     * Booleans are bound as integers, as MySQL has no boolean type.
     *
     * @param int|string $key
     * @param mixed $value
     * @return array{int|string|null, int}
     * @throws QueryException
     */
    private static function normalize(int|string $key, mixed $value): array
    {

        return match (true) {
            $value === null => [null, PDO::PARAM_NULL],
            is_bool($value) => [(int)$value, PDO::PARAM_INT],
            is_int($value) => [$value, PDO::PARAM_INT],
            is_float($value), is_string($value), $value instanceof Stringable => [(string)$value, PDO::PARAM_STR],
            default => throw new QueryException('Unable to execute query: invalid value for parameter (' . Identifier::describe((string)$key) . ')')
        };

    }

}
