<?php

declare(strict_types=1);

namespace Bayfront\SimplePdo;

use Bayfront\SimplePdo\Exceptions\QueryException;

/**
 * Validates and quotes SQL identifiers (tables, columns and aliases).
 */
final class Identifier
{

    private const string SEGMENT_PATTERN = '/^[A-Za-z_][A-Za-z0-9_$]*\z/';

    // One or more segments separated by "."
    private const string IDENTIFIER_PATTERN = '/^[A-Za-z_][A-Za-z0-9_$]*(?:\.[A-Za-z_][A-Za-z0-9_$]*)*\z/';

    // The same, or with "*" in place of the last segment
    private const string WILDCARD_PATTERN = '/^(?:[A-Za-z_][A-Za-z0-9_$]*\.)*(?:[A-Za-z_][A-Za-z0-9_$]*|\*)\z/';

    private const int DESCRIBE_LENGTH = 64;

    /**
     * Make a value safe to include in an exception message.
     *
     * Values which may come from user input are shortened,
     * and characters which could be used for markup are replaced with "?".
     *
     * @internal
     * @param string $value
     * @return string
     */
    public static function describe(string $value): string
    {

        $value = (string)preg_replace('/[^\w .$*!:,()=;%>+\-]/', '?', $value);

        if (strlen($value) > self::DESCRIBE_LENGTH) {
            return substr($value, 0, self::DESCRIBE_LENGTH) . '...';
        }

        return $value;

    }

    /**
     * Validate and backtick-quote an identifier.
     *
     * Dot-notation (table.column) is supported.
     *
     * @param string $identifier
     * @param bool $allow_wildcard Allow a trailing "*", such as table.*
     * @return string
     * @throws QueryException
     */
    public static function quote(string $identifier, bool $allow_wildcard = false): string
    {

        // A single regex validates every segment, as it is faster than validating each segment separately

        if (!preg_match($allow_wildcard ? self::WILDCARD_PATTERN : self::IDENTIFIER_PATTERN, $identifier)) {
            throw new QueryException('Unable to build query: invalid identifier (' . self::describe($identifier) . ')');
        }

        if ($identifier === '*') {
            return '*';
        }

        if (str_ends_with($identifier, '.*')) {
            return '`' . str_replace('.', '`.`', substr($identifier, 0, -2)) . '`.*';
        }

        return '`' . str_replace('.', '`.`', $identifier) . '`';

    }

    /**
     * Split an identifier with an optional alias ("name", "name alias" or "name AS alias").
     *
     * The alias is validated, but the name is not.
     *
     * @param string $identifier
     * @return array{string, string|null} Name, and alias or null
     * @throws QueryException
     */
    public static function split(string $identifier): array
    {

        if (!preg_match('/^(\S+)(?:\s+(?:AS\s+)?(\S+))?$/i', trim($identifier), $matches)) {
            throw new QueryException('Unable to build query: invalid identifier (' . self::describe($identifier) . ')');
        }

        $alias = $matches[2] ?? null;

        if ($alias !== null && !preg_match(self::SEGMENT_PATTERN, $alias)) {
            throw new QueryException('Unable to build query: invalid alias (' . self::describe($alias) . ')');
        }

        return [$matches[1], $alias];

    }

    /**
     * Validate and quote an identifier with an optional alias.
     *
     * @param string $identifier
     * @return string
     * @throws QueryException
     */
    public static function quoteWithAlias(string $identifier): string
    {

        [$name, $alias] = self::split($identifier);

        if ($alias === null) {
            return self::quote($name);
        }

        return self::quote($name) . ' AS ' . self::quote($alias);

    }

}
