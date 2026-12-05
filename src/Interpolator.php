<?php

namespace Bayfront\SimplePdo;

use PDO;

/**
 * Inserts query parameters into a prepared query for debugging purposes.
 */
final class Interpolator
{

    /**
     * Replaces placeholders of a query with their quoted values.
     *
     * This is for debugging purposes only, and the result should never be executed.
     *
     * @param PDO $pdo
     * @param string $query
     * @param array $params
     * @return string
     */
    public static function interpolate(PDO $pdo, string $query, array $params): string
    {

        if (empty($params)) {
            return $query;
        }

        $position = 0;

        return preg_replace_callback('/\?|:(\w+)/', function (array $matches) use ($params, $pdo, &$position): string {

            $key = $matches[0] === '?' ? $position++ : $matches[1];

            if (!array_key_exists($key, $params)) {
                return $matches[0];
            }

            return match (true) {
                is_null($params[$key]) => 'NULL',
                is_bool($params[$key]) => $params[$key] ? '1' : '0',
                is_int($params[$key]), is_float($params[$key]) => (string)$params[$key],
                default => $pdo->quote((string)$params[$key]),
            };

        }, $query);

    }

}
