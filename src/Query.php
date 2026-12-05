<?php /** @noinspection PhpUnused */

declare(strict_types=1);

namespace Bayfront\SimplePdo;

use Bayfront\SimplePdo\Exceptions\QueryException;
use Generator;
use PDO;
use PDOStatement;
use Stringable;

class Query
{

    protected PDO $pdo; // Instance

    public function __construct(PDO $pdo)
    {
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION); // Throw exceptions
        $this->pdo = $pdo;
    }

    /*
     * $query array keys
     */
    private const string QUERY_FROM = 'from';
    private const string QUERY_DISTINCT = 'distinct';
    private const string QUERY_JOINS = 'joins';
    private const string QUERY_COLUMNS = 'columns';
    private const string QUERY_WHERE = 'where';
    private const string QUERY_GROUP = 'group';
    private const string QUERY_SORT = 'sort';
    private const string QUERY_LIMIT = 'limit';
    private const string QUERY_OFFSET = 'offset';

    private array $query = [];

    private array $placeholders = [];

    private array $join_placeholders = []; // Placeholders of join conditions, which come before all others

    private array $json_columns = []; // Result label => keys used to nest the value

    private string $table = '';

    /**
     * Clear all query data so the instance can be used to build a new query.
     *
     * To reuse a partially built query, use "clone" instead.
     *
     * @return self
     */
    public function reset(): self
    {
        $this->query = [];
        $this->placeholders = [];
        $this->join_placeholders = [];
        $this->json_columns = [];
        $this->table = '';
        return $this;
    }

    /**
     * Mark a string as a raw SQL expression, such as a MySQL function.
     *
     * It will be injected into the query as-is, so it must NEVER contain user input.
     * Bound values are not supported.
     *
     * Can be used in select(), where() (as the column or value), groupBy() and orderBy().
     *
     * @param string $sql
     * @return Raw
     */
    public static function raw(string $sql): Raw
    {
        return new Raw($sql);
    }

    /**
     * Define the table to query.
     *
     * An alias can be used with the format of "table alias" or "table AS alias".
     *
     * @param string $table
     * @return self
     * @throws QueryException
     */
    public function table(string $table): self
    {

        [$name, $alias] = Identifier::split($table);

        $this->query[self::QUERY_FROM] = ' FROM ' . Identifier::quoteWithAlias($table);

        $this->table = $alias ?? $name;

        return $this;
    }

    /**
     * Add a DISTINCT clause to the query.
     *
     * @return self
     */
    public function distinct(): self
    {
        $this->query[self::QUERY_DISTINCT] = 'DISTINCT ';
        return $this;
    }

    /**
     * Add a JOIN clause to the query.
     *
     * @param string $type
     * @param string $table
     * @param string $col1
     * @param string $col2
     * @param array $conditions (Additional conditions joined with AND)
     * @return self
     * @throws QueryException
     */
    private function addJoin(string $type, string $table, string $col1, string $col2, array $conditions = []): self
    {

        $sql = ' ' . $type . ' JOIN ' . Identifier::quoteWithAlias($table)
            . ' ON ' . Identifier::quote($col1) . ' = ' . Identifier::quote($col2);

        $placeholders = [];

        foreach ($conditions as $column => $value) {

            $column_name = (string)$column; // Used for exception messages

            $column = Identifier::quote($column_name);

            if ($value === null) {

                $sql .= ' AND ' . $column . ' IS NULL';

            } else if (is_array($value)) {

                if (empty($value)) {
                    throw new QueryException('Unable to build query: no values specified for column (' . $column_name . ')');
                }

                foreach ($value as $val) {
                    $placeholders[] = $this->toPlaceholder($val, $column_name);
                }

                $sql .= ' AND ' . $column . ' IN (' . implode(',', array_fill(0, count($value), '?')) . ')';

            } else {

                $placeholders[] = $this->toPlaceholder($value, $column_name);
                $sql .= ' AND ' . $column . ' = ?';

            }

        }

        $this->query[self::QUERY_JOINS][] = $sql;
        $this->join_placeholders = array_merge($this->join_placeholders, $placeholders);

        return $this;

    }

    /**
     * Get all query parameters, in the order they appear in the query.
     *
     * @return array
     */
    private function getParameters(): array
    {
        return array_merge($this->join_placeholders, $this->placeholders);
    }

    /**
     * Add INNER JOIN clause to the query.
     *
     * @param string $table
     * @param string $col1
     * @param string $col2
     * @param array $conditions (Additional conditions joined with AND, as column => value)
     * @return self
     * @throws QueryException
     */
    public function innerJoin(string $table, string $col1, string $col2, array $conditions = []): self
    {
        return $this->addJoin('INNER', $table, $col1, $col2, $conditions);
    }

    /**
     * Add LEFT JOIN clause to the query.
     *
     * @param string $table
     * @param string $col1
     * @param string $col2
     * @param array $conditions (Additional conditions joined with AND, as column => value)
     * @return self
     * @throws QueryException
     */
    public function leftJoin(string $table, string $col1, string $col2, array $conditions = []): self
    {
        return $this->addJoin('LEFT', $table, $col1, $col2, $conditions);
    }

    /**
     * Add RIGHT JOIN clause to the query.
     *
     * @param string $table
     * @param string $col1
     * @param string $col2
     * @param array $conditions (Additional conditions joined with AND, as column => value)
     * @return self
     * @throws QueryException
     */
    public function rightJoin(string $table, string $col1, string $col2, array $conditions = []): self
    {
        return $this->addJoin('RIGHT', $table, $col1, $col2, $conditions);
    }

    /**
     * Validate the keys of a JSON path (KEY->KEY).
     *
     * @param string $path
     * @return string (Path in the format used by MySQL)
     * @throws QueryException
     */
    private function jsonPath(string $path): string
    {

        $keys = explode('->', $path);

        foreach ($keys as $key) {

            if (!preg_match('/^[A-Za-z0-9_]+\z/', $key)) {
                throw new QueryException('Unable to build query: invalid JSON key (' . $key . ')');
            }

        }

        return implode('.', $keys);

    }

    /**
     * Validate and quote a column, adding the table name if needed (support for joins).
     *
     * @param string $column
     * @return string
     * @throws QueryException
     */
    private function qualify(string $column): string
    {

        if (!str_contains($column, '.') && $this->table !== '') {
            $column = $this->table . '.' . $column;
        }

        return Identifier::quote($column, true);

    }

    /**
     * Parse column, including JSON keys with the format of COLUMN->KEY.
     *
     * @param string $column
     * @return string
     * @throws QueryException
     */
    private function parseColumn(string $column): string
    {

        if (str_contains($column, '->')) { // JSON

            $json = explode('->', $column, 2);

            return $this->qualify($json[0]) . "->>'$." . $this->jsonPath($json[1]) . "'";

        }

        return $this->qualify($column);

    }

    /**
     * Resolve a column, or raw expression, to SQL.
     *
     * @param string|Raw $column
     * @return string
     * @throws QueryException
     */
    private function resolveColumn(string|Raw $column): string
    {

        if ($column instanceof Raw) {
            return $column->sql;
        }

        return $this->parseColumn($column);

    }

    /**
     * Define column(s) to select.
     *
     * If the column type is JSON, keys from within the JSON string can be selected with the format of COLUMN->KEY.
     * The field will be returned as a multidimensional array.
     * JSON fields which do not exist are returned with a value of null.
     *
     * If no columns are selected, all columns will be returned.
     *
     * @param array|string|Raw $columns
     * @return self
     * @throws QueryException
     */
    public function select(array|string|Raw $columns): self
    {

        if (!is_array($columns)) {
            $columns = [$columns];
        }

        foreach ($columns as $column) {

            if ($column instanceof Raw) {
                $this->query[self::QUERY_COLUMNS][] = $column->sql;
                continue;
            }

            [$name, $alias] = Identifier::split($column); // Allow for spaces, such as with "... AS x"

            if (str_contains($name, '->')) { // JSON

                $json = explode('->', $name, 2);

                $sql = $this->qualify($json[0]) . "->>'$." . $this->jsonPath($json[1]) . "'";

                if ($alias === null) {

                    $segments = explode('.', $json[0]);
                    $col = end($segments);

                    $label = $col . '->' . $json[1];

                    $this->json_columns[$label] = array_merge([$col], explode('->', $json[1]));

                    $sql .= ' AS `' . $label . '`'; // Segments have been validated

                } else {
                    $sql .= ' AS ' . Identifier::quote($alias);
                }

            } else {

                $sql = $this->qualify($name);

                if ($alias !== null) {
                    $sql .= ' AS ' . Identifier::quote($alias);
                }

            }

            $this->query[self::QUERY_COLUMNS][] = $sql;

        }

        return $this;

    }

    /*
     * Operators
     */
    public const string OPERATOR_EQUALS = 'eq';
    public const string OPERATOR_DOES_NOT_EQUAL = '!eq';
    public const string OPERATOR_LESS_THAN = 'lt';
    public const string OPERATOR_GREATER_THAN = 'gt';
    public const string OPERATOR_LESS_THAN_OR_EQUAL = 'le';
    public const string OPERATOR_GREATER_THAN_OR_EQUAL = 'ge';
    public const string OPERATOR_STARTS_WITH = 'sw';
    public const string OPERATOR_DOES_NOT_START_WITH = '!sw';
    public const string OPERATOR_STARTS_WITH_INSENSITIVE = 'isw';
    public const string OPERATOR_DOES_NOT_START_WITH_INSENSITIVE = '!isw';
    public const string OPERATOR_ENDS_WITH = 'ew';
    public const string OPERATOR_DOES_NOT_END_WITH = '!ew';
    public const string OPERATOR_ENDS_WITH_INSENSITIVE = 'iew';
    public const string OPERATOR_DOES_NOT_END_WITH_INSENSITIVE = '!iew';
    public const string OPERATOR_HAS = 'has';
    public const string OPERATOR_DOES_NOT_HAVE = '!has';
    public const string OPERATOR_HAS_INSENSITIVE = 'ihas';
    public const string OPERATOR_DOES_NOT_HAVE_INSENSITIVE = '!ihas';
    public const string OPERATOR_IN = 'in';
    public const string OPERATOR_NOT_IN = '!in';
    public const string OPERATOR_NULL = 'null';
    public const string OPERATOR_NOT_NULL = '!null';

    public const string VALUE_TRUE = 'true';
    public const string VALUE_FALSE = 'false';

    public const string CONDITION_AND = 'AND';
    public const string CONDITION_OR = 'OR';

    // Operator => SQL operator

    private const array COMPARISON_OPERATORS = [
        self::OPERATOR_EQUALS => '=',
        self::OPERATOR_DOES_NOT_EQUAL => '!=',
        self::OPERATOR_LESS_THAN => '<',
        self::OPERATOR_GREATER_THAN => '>',
        self::OPERATOR_LESS_THAN_OR_EQUAL => '<=',
        self::OPERATOR_GREATER_THAN_OR_EQUAL => '>='
    ];

    // Operator => [SQL operator, case-sensitive (BINARY), value prefix, value suffix]

    private const array LIKE_OPERATORS = [
        self::OPERATOR_STARTS_WITH => ['LIKE', true, '', '%'],
        self::OPERATOR_DOES_NOT_START_WITH => ['NOT LIKE', true, '', '%'],
        self::OPERATOR_STARTS_WITH_INSENSITIVE => ['LIKE', false, '', '%'],
        self::OPERATOR_DOES_NOT_START_WITH_INSENSITIVE => ['NOT LIKE', false, '', '%'],
        self::OPERATOR_ENDS_WITH => ['LIKE', true, '%', ''],
        self::OPERATOR_DOES_NOT_END_WITH => ['NOT LIKE', true, '%', ''],
        self::OPERATOR_ENDS_WITH_INSENSITIVE => ['LIKE', false, '%', ''],
        self::OPERATOR_DOES_NOT_END_WITH_INSENSITIVE => ['NOT LIKE', false, '%', ''],
        self::OPERATOR_HAS => ['LIKE', true, '%', '%'],
        self::OPERATOR_DOES_NOT_HAVE => ['NOT LIKE', true, '%', '%'],
        self::OPERATOR_HAS_INSENSITIVE => ['LIKE', false, '%', '%'],
        self::OPERATOR_DOES_NOT_HAVE_INSENSITIVE => ['NOT LIKE', false, '%', '%']
    ];

    /**
     * Validate a value to be bound to a placeholder.
     *
     * @param mixed $value
     * @param string $column
     * @return mixed
     * @throws QueryException
     */
    private function toPlaceholder(mixed $value, string $column): mixed
    {

        if (is_bool($value)) {
            return (int)$value;
        }

        if ($value === null || is_scalar($value)) {
            return $value;
        }

        if ($value instanceof Stringable) {
            return (string)$value;
        }

        throw new QueryException('Unable to build query: invalid value for column (' . $column . ')');

    }

    /**
     * Escape the wildcard characters of a LIKE value.
     *
     * @param string $value
     * @return string
     */
    private function escapeLike(string $value): string
    {
        return addcslashes($value, '\\%_');
    }

    /**
     * @param string $condition (and/or)
     * @param string|Raw $column
     * @param string $operator
     * @param mixed $value
     * @return void
     * @throws QueryException
     */
    private function addCondition(string $condition, string|Raw $column, string $operator, mixed $value): void
    {

        if (!isset($this->query[self::QUERY_WHERE])) {
            $condition = ' WHERE ';
        } else if (str_ends_with($this->query[self::QUERY_WHERE], '(')) {
            $condition = '';
        } else {
            $condition = ' ' . $condition . ' ';
        }

        $column_name = (string)$column; // Used for exception messages

        $column = $this->resolveColumn($column);

        $placeholders = [];

        if (isset(self::COMPARISON_OPERATORS[$operator])) {

            if ($value === null && $operator === self::OPERATOR_EQUALS) {

                $condition .= $column . ' IS NULL';

            } else if ($value === null && $operator === self::OPERATOR_DOES_NOT_EQUAL) {

                $condition .= $column . ' IS NOT NULL';

            } else if ($value instanceof Raw) {

                $condition .= $column . ' ' . self::COMPARISON_OPERATORS[$operator] . ' ' . $value->sql;

            } else {

                $placeholders[] = $this->toPlaceholder($value, $column_name);
                $condition .= $column . ' ' . self::COMPARISON_OPERATORS[$operator] . ' ?';

            }

        } else if (isset(self::LIKE_OPERATORS[$operator])) {

            [$like, $binary, $prefix, $suffix] = self::LIKE_OPERATORS[$operator];

            $condition .= ($binary ? 'BINARY ' : '') . $column . ' ' . $like . ' ';

            if ($value instanceof Raw) {

                $condition .= $value->sql;

            } else {

                $placeholders[] = $prefix . $this->escapeLike((string)$this->toPlaceholder($value, $column_name)) . $suffix;
                $condition .= '?';

            }

        } else if ($operator === self::OPERATOR_IN || $operator === self::OPERATOR_NOT_IN) {

            $in = $operator === self::OPERATOR_IN ? ' IN (' : ' NOT IN (';

            if ($value instanceof Raw) {

                $condition .= $column . $in . $value->sql . ')';

            } else {

                // Accepts an array, or comma-separated values

                $in_values = is_array($value) ? array_values($value) : explode(',', (string)$value);

                if (empty($in_values)) {
                    throw new QueryException('Unable to build query: no values specified for column (' . $column_name . ')');
                }

                foreach ($in_values as $val) {
                    $placeholders[] = $this->toPlaceholder($val, $column_name);
                }

                $condition .= $column . $in . implode(',', array_fill(0, count($in_values), '?')) . ')';

            }

        } else if ($operator === self::OPERATOR_NULL || $operator === self::OPERATOR_NOT_NULL) {

            $is_true = $value === true || $value === self::VALUE_TRUE;
            $is_false = $value === false || $value === self::VALUE_FALSE;

            if (!$is_true && !$is_false) {
                throw new QueryException('Unable to build query: invalid value for operator (' . $operator . ')');
            }

            $condition .= $column . (($operator === self::OPERATOR_NULL) === $is_true ? ' IS NULL' : ' IS NOT NULL');

        } else {

            throw new QueryException('Unable to build query: invalid operator (' . $operator . ') for column (' . $column_name . ')');

        }

        if (!isset($this->query[self::QUERY_WHERE])) {
            $this->query[self::QUERY_WHERE] = $condition;
        } else {
            $this->query[self::QUERY_WHERE] .= $condition;
        }

        $this->placeholders = array_merge($this->placeholders, $placeholders);

    }

    /**
     * Adds a WHERE/AND WHERE clause to the query.
     *
     * If the column type is JSON, keys from within the JSON string can be searched with the format of COLUMN->KEY.
     * JSON fields which do not exist are treated as null.
     *
     * Available operators are:
     *
     * - eq (equals)
     * - !eq (does not equal)
     * - lt (less than)
     * - gt (greater than)
     * - le (less than or equal to)
     * - ge (greater than or equal to)
     * - sw (starts with)
     * - !sw (does not start with)
     * - isw (starts with - case-insensitive)
     * - !isw (does not start with - case-insensitive)
     * - ew (ends with)
     * - !ew (does not end with)
     * - iew (ends with - case-insensitive)
     * - !iew (does not end with - case-insensitive)
     * - has (has)
     * - !has (does not have)
     * - ihas (has - case-insensitive)
     * - !ihas (does not have - case-insensitive)
     * - in (in)
     * - !in (not in)
     * - null (null)
     * - !null (not null)
     *
     * The OPERATOR_* constants can be used for this purpose.
     *
     * The in and !in operators accept an array, or multiple comma-separated values.
     *
     * The "null" and "!null" operators accept one of two values: "true" and "false" (or a boolean).
     * The VALUE_* constants can be used for this purpose.
     *
     * The eq and !eq operators with a null value will check for IS NULL and IS NOT NULL.
     *
     * Wildcard characters (% and _) within a value used with the starts with, ends with and has operators
     * are matched literally.
     *
     * The column and value can be a raw expression, such as a MySQL function, by using raw().
     * Raw expressions are injected into the query as-is, so they must never contain user input.
     *
     * @param string|Raw $column
     * @param string $operator
     * @param mixed $value
     * @return self
     * @throws QueryException
     */
    public function where(string|Raw $column, string $operator, mixed $value): self
    {
        $this->addCondition(self::CONDITION_AND, $column, $operator, $value);
        return $this;
    }

    /**
     * Adds an OR/AND OR clause to the query.
     *
     * See where().
     *
     * @param string|Raw $column
     * @param string $operator
     * @param mixed $value
     * @return $this
     * @throws QueryException
     */
    public function orWhere(string|Raw $column, string $operator, mixed $value): self
    {
        $this->addCondition(self::CONDITION_OR, $column, $operator, $value);
        return $this;
    }

    /**
     * Start new clause with opening parentheses.
     *
     * @param string $condition
     * @return $this
     * @throws QueryException
     */
    public function startGroup(string $condition): self
    {

        if ($condition !== self::CONDITION_AND && $condition !== self::CONDITION_OR) {
            throw new QueryException('Unable to build query: invalid condition (' . $condition . ')');
        }

        if (!isset($this->query[self::QUERY_WHERE])) {
            $this->query[self::QUERY_WHERE] = ' WHERE (';
        } else if (str_ends_with($this->query[self::QUERY_WHERE], '(')) { // First item of a group
            $this->query[self::QUERY_WHERE] .= '(';
        } else {
            $this->query[self::QUERY_WHERE] .= ' ' . $condition . ' (';
        }

        return $this;

    }

    /**
     * End clause with closing parentheses.
     *
     * @return $this
     */
    public function endGroup(): self
    {

        if (isset($this->query[self::QUERY_WHERE])) {
            $this->query[self::QUERY_WHERE] .= ')';
        }

        return $this;

    }

    /**
     * Adds a GROUP BY clause.
     *
     * @param array $columns (Columns, or raw expressions)
     * @return self
     * @throws QueryException
     */
    public function groupBy(array $columns): self
    {

        if (empty($columns)) {
            return $this;
        }

        $groups = [];

        foreach ($columns as $column) {
            $groups[] = $this->resolveColumn($column);
        }

        $this->query[self::QUERY_GROUP] = ' GROUP BY ' . implode(', ', $groups);

        return $this;

    }

    /**
     * Adds an ORDER BY clause.
     *
     * Values in the $columns array without a prefix or prefixed with a "+" will be ordered ascending.
     * Values in the $columns array prefixed with a "-" will be ordered descending.
     *
     * If the column type is JSON, keys from within the JSON string can be ordered with the format of COLUMN->KEY.
     * JSON fields which do not exist are treated as null.
     *
     * Raw expressions will be ordered ascending.
     *
     * @param array $columns
     * @return self
     * @throws QueryException
     */
    public function orderBy(array $columns): self
    {

        if (empty($columns)) {
            return $this;
        }

        $sorts = [];

        foreach ($columns as $column) {

            $direction = ' ASC';

            if (is_string($column)) {

                if (str_starts_with($column, '-')) {

                    $column = ltrim($column, '-');
                    $direction = ' DESC';

                } else {

                    /*
                     * The + character may have been interpreted as a space if the URL
                     * was not encoded. Therefore, spaces must be trimmed from this string.
                     */

                    $column = ltrim(ltrim($column, '+'), ' ');

                }

            }

            $sorts[] = $this->resolveColumn($column) . $direction;

        }

        $this->query[self::QUERY_SORT] = ' ORDER BY ' . implode(', ', $sorts);

        return $this;

    }

    /**
     * Adds an ORDER BY RAND() clause.
     *
     * @return self
     */
    public function orderByRand(): self
    {
        $this->query[self::QUERY_SORT] = ' ORDER BY RAND()';
        return $this;
    }

    /**
     * Adds a LIMIT clause.
     *
     * @param int $limit
     * @return self
     */
    public function limit(int $limit): self
    {
        $this->query[self::QUERY_LIMIT] = ' LIMIT ' . $limit;
        return $this;
    }

    /**
     * Adds an OFFSET clause.
     *
     * @param int $offset
     * @return self
     */
    public function offset(int $offset): self
    {
        $this->query[self::QUERY_OFFSET] = ' OFFSET ' . $offset;
        return $this;
    }

    /**
     * Build the query.
     *
     * @return string
     */
    protected function getQuery(): string
    {

        return 'SELECT ' . ($this->query[self::QUERY_DISTINCT] ?? '')
            . implode(', ', $this->query[self::QUERY_COLUMNS] ?? ['*'])
            . ($this->query[self::QUERY_FROM] ?? '')
            . implode('', $this->query[self::QUERY_JOINS] ?? [])
            . ($this->query[self::QUERY_WHERE] ?? '')
            . ($this->query[self::QUERY_GROUP] ?? '')
            . ($this->query[self::QUERY_SORT] ?? '')
            . ($this->query[self::QUERY_LIMIT] ?? '')
            . ($this->query[self::QUERY_OFFSET] ?? '');

    }

    /**
     * Prepare and execute a query.
     *
     * @param string $query
     * @return PDOStatement
     */
    private function execute(string $query): PDOStatement
    {

        $stmt = $this->pdo->prepare($query);

        $stmt->execute($this->getParameters());

        return $stmt;

    }

    /**
     * Format the result of a query.
     *
     * @param array $result
     * @return array
     */
    private function formatResult(array $result): array
    {

        foreach ($this->json_columns as $label => $keys) {

            if (!array_key_exists($label, $result)) {
                continue;
            }

            $value = $result[$label];

            unset($result[$label]);

            $ref = &$result;

            foreach ($keys as $key) {

                if (!isset($ref[$key]) || !is_array($ref[$key])) {
                    $ref[$key] = [];
                }

                $ref = &$ref[$key];

            }

            $ref = $value;

            unset($ref);

        }

        return $result;

    }

    /**
     * Get the result set from a table.
     *
     * @return array
     */
    public function get(): array
    {

        $result = $this->execute($this->getQuery())->fetchAll(PDO::FETCH_ASSOC);

        if (empty($this->json_columns)) {
            return $result;
        }

        return array_map([$this, 'formatResult'], $result);

    }

    /**
     * Get the result set from a table, one row at a time.
     *
     * NOTE: To avoid buffering the entire result set in memory,
     * the PDO connection must be created with PDO::MYSQL_ATTR_USE_BUFFERED_QUERY set to false.
     *
     * @return Generator
     */
    public function cursor(): Generator
    {

        $stmt = $this->execute($this->getQuery());

        while (($row = $stmt->fetch(PDO::FETCH_ASSOC)) !== false) {
            yield $this->formatResult($row);
        }

    }

    /**
     * Get a single row from a table, or false on failure.
     *
     * @return mixed
     */
    public function row(): mixed
    {

        $result = $this->execute($this->getQuery())->fetch(PDO::FETCH_ASSOC);

        if (is_array($result)) {
            return $this->formatResult($result);
        }

        return $result;

    }

    /**
     * Get a single column of a single row of a table, or false if not existing.
     *
     * @return mixed
     */
    public function single(): mixed
    {
        return $this->execute($this->getQuery())->fetchColumn();
    }

    /**
     * Returns last query, optionally with its parameters inserted.
     *
     * Including parameters is for debugging purposes only, and the result should never be executed.
     *
     * @param bool $include_parameters
     * @return string
     */
    public function getLastQuery(bool $include_parameters = false): string
    {

        if ($include_parameters) {
            return Interpolator::interpolate($this->pdo, $this->getQuery(), $this->getParameters());
        }

        return $this->getQuery();
    }

    /**
     * Returns last query parameters.
     *
     * @return array
     */
    public function getLastParameters(): array
    {
        return $this->getParameters();
    }

    public const string AGGREGATE_AVG = 'AVG';
    public const string AGGREGATE_AVG_DISTINCT = 'AVG_DISTINCT';
    public const string AGGREGATE_COUNT = 'COUNT';
    public const string AGGREGATE_COUNT_DISTINCT = 'COUNT_DISTINCT';
    public const string AGGREGATE_MAX = 'MAX';
    public const string AGGREGATE_MIN = 'MIN';
    public const string AGGREGATE_SUM = 'SUM';
    public const string AGGREGATE_SUM_DISTINCT = 'SUM_DISTINCT';

    // Aggregate => SQL format

    private const array AGGREGATES = [
        self::AGGREGATE_AVG => 'AVG(%s)',
        self::AGGREGATE_AVG_DISTINCT => 'AVG(DISTINCT %s)',
        self::AGGREGATE_COUNT => 'COUNT(%s)',
        self::AGGREGATE_COUNT_DISTINCT => 'COUNT(DISTINCT %s)',
        self::AGGREGATE_MAX => 'MAX(%s)',
        self::AGGREGATE_MIN => 'MIN(%s)',
        self::AGGREGATE_SUM => 'SUM(%s)',
        self::AGGREGATE_SUM_DISTINCT => 'SUM(DISTINCT %s)'
    ];

    /**
     * Return calculation of an aggregate function.
     *
     * The query's ORDER BY, LIMIT and OFFSET clauses are not used.
     *
     * @param string $aggregate (Any AGGREGATE_* constant)
     * @param string $column
     * @param int $decimals
     * @return float
     * @throws QueryException
     */
    public function aggregate(string $aggregate, string $column = '*', int $decimals = 2): float
    {

        if (!isset(self::AGGREGATES[$aggregate])) {
            throw new QueryException('Unable to build query: invalid aggregate (' . $aggregate . ')');
        }

        $query = 'SELECT ' . sprintf(self::AGGREGATES[$aggregate], $column === '*' ? '*' : $this->parseColumn($column))
            . ($this->query[self::QUERY_FROM] ?? '')
            . implode('', $this->query[self::QUERY_JOINS] ?? [])
            . ($this->query[self::QUERY_WHERE] ?? '')
            . ($this->query[self::QUERY_GROUP] ?? '');

        return round((float)$this->execute($query)->fetchColumn(), $decimals);

    }

}
