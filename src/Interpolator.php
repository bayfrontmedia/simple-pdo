<?php /** @noinspection PhpPluralMixedCanBeReplacedWithArrayInspection */

declare(strict_types=1);

namespace Bayfront\SimplePdo;

use PDO;
use Stringable;

/**
 * Inserts query parameters into a prepared query for debugging purposes.
 *
 * @internal
 */
final class Interpolator
{

    // Quoted strings and identifiers (which are skipped), or a placeholder
    private const string TOKEN_PATTERN = '/\'(?:[^\'\\\\]|\\\\.|\'\')*\'|"(?:[^"\\\\]|\\\\.|"")*"|`(?:[^`]|``)*`|\?|:(\w+)/s';

    /**
     * Replaces placeholders of a query with their quoted values.
     *
     * This is for debugging purposes only, and the result should never be executed.
     *
     * Placeholders within quoted strings and identifiers are not replaced,
     * as they are not placeholders.
     *
     * @param PDO $pdo
     * @param string $query
     * @param array<mixed> $params
     * @return string
     */
    public static function interpolate(PDO $pdo, string $query, array $params): string
    {

        if (empty($params)) {
            return $query;
        }

        $values = [];

        foreach ($params as $key => $value) { // Named placeholders may be given with or without a leading ":"
            $values[is_string($key) ? ltrim($key, ':') : $key] = $value;
        }

        $position = 0;

        return (string)preg_replace_callback(self::TOKEN_PATTERN, function (array $matches) use ($values, $pdo, &$position): string {

            if (in_array($matches[0][0], ["'", '"', '`'], true)) { // Quoted string or identifier
                return $matches[0];
            }

            $key = $matches[0] === '?' ? $position++ : ($matches[1] ?? '');

            if (!array_key_exists($key, $values)) {
                return $matches[0];
            }

            $value = $values[$key];

            return match (true) {
                $value === null => 'NULL',
                is_bool($value) => $value ? '1' : '0',
                is_int($value), is_float($value) => (string)$value,
                is_string($value), $value instanceof Stringable => (string)$pdo->quote((string)$value),
                default => $matches[0]
            };

        }, $query);

    }

}
