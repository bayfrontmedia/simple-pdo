<?php /** @noinspection PhpPluralMixedCanBeReplacedWithArrayInspection */

declare(strict_types=1);

namespace Bayfront\SimplePdo;

use Bayfront\SimplePdo\Exceptions\QueryException;
use Closure;
use Generator;
use PDO;
use PDOException;
use PDOStatement;
use Stringable;

final class Query
{

    public const string VALUE_TRUE = 'true';
    public const string VALUE_FALSE = 'false';

    private const string WHERE_OPEN = 'open';
    private const string WHERE_CLOSE = 'close';
    private const string WHERE_CONDITION = 'condition';

    private const string JSON_KEY_PATTERN = '/^[A-Za-z0-9_]+\z/';

    private PDO $pdo;

    /** @var (Closure(float): void)|null */
    private ?Closure $on_execute;

    private string $table = ''; // Table name or alias, used to qualify columns
    private string $from = '';
    private bool $distinct = false;

    /** @var list<string> */
    private array $joins = [];

    /** @var list<string> */
    private array $columns = [];

    /** @var list<array{string, string, string}> Type, condition (AND/OR) and SQL */
    private array $where = [];

    private int $group_depth = 0;
    private string $group_by = '';
    private string $order_by = '';
    private ?int $limit = null;
    private ?int $offset = null;

    /** @var list<mixed> Parameters of join conditions, which come before all others */
    private array $join_params = [];

    /** @var list<mixed> */
    private array $where_params = [];

    /** @var array<string, array{string, non-empty-list<string>}> Query label => [qualified column, JSON keys] of each selected JSON key */
    private array $json_selections = [];

    /** @var array<string, array{string, non-empty-list<string>, string}> Query label => [result column, JSON keys, result label] used to nest the value */
    private array $json_columns = [];

    /** @var array<string, true> Aliases defined in select(), which can be used by groupBy() and orderBy() */
    private array $aliases = [];

    /**
     * Constructor.
     *
     * Use Db::table() to create a query which records its duration in the Db instance.
     *
     * @param PDO $pdo
     * @param (Closure(float): void)|null $on_execute Receives the duration in seconds of each executed query
     */
    public function __construct(PDO $pdo, ?Closure $on_execute = null)
    {
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION); // Throw exceptions
        $this->pdo = $pdo;
        $this->on_execute = $on_execute;
    }

    /**
     * Clear all query data so the instance can be used to build a new query.
     *
     * To reuse a partially built query, use "clone" instead.
     *
     * @return self
     */
    public function reset(): self
    {
        $this->table = '';
        $this->from = '';
        $this->distinct = false;
        $this->joins = [];
        $this->columns = [];
        $this->where = [];
        $this->group_depth = 0;
        $this->group_by = '';
        $this->order_by = '';
        $this->limit = null;
        $this->offset = null;
        $this->join_params = [];
        $this->where_params = [];
        $this->json_selections = [];
        $this->json_columns = [];
        $this->aliases = [];
        return $this;
    }

    /**
     * Mark a string as a raw SQL expression, such as a MySQL function (e.g. NOW()).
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
     * A table is required, and a QueryException is thrown when executing a query without one.
     *
     * An alias can be used with the format of "table alias" or "table AS alias".
     *
     * All table and column names used by the query builder must be valid identifiers
     * (letters, numbers, _ and $, not starting with a number, with . separating the table from the column).
     * They are quoted automatically, and a QueryException is thrown for anything else.
     *
     * Columns without a table name are prefixed with the table (or its alias) defined here.
     * When using joins, columns of the joined tables must include the table name, such as vendors.name.
     *
     * @param string $table
     * @return self
     * @throws QueryException
     */
    public function table(string $table): self
    {

        [$name, $alias] = Identifier::split($table);

        $this->from = ' FROM ' . Identifier::quote($name) . ($alias === null ? '' : ' AS ' . Identifier::quote($alias));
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
        $this->distinct = true;
        return $this;
    }

    /**
     * Add a JOIN clause to the query.
     *
     * @param string $type
     * @param string $table
     * @param string $col1
     * @param string $col2
     * @param array<mixed> $conditions Additional conditions joined with AND
     * @return self
     * @throws QueryException
     */
    private function addJoin(string $type, string $table, string $col1, string $col2, array $conditions): self
    {

        $sql = ' ' . $type . ' JOIN ' . Identifier::quoteWithAlias($table)
            . ' ON ' . Identifier::quote($col1) . ' = ' . Identifier::quote($col2);

        $params = [];

        foreach ($conditions as $column => $value) {

            $column_name = (string)$column;
            $column = Identifier::quote($column_name);

            if ($value === null) {

                $sql .= ' AND ' . $column . ' IS NULL';

            } else if (is_array($value)) {

                if (empty($value)) {
                    throw new QueryException('Unable to build query: no values specified for column (' . Identifier::describe($column_name) . ')');
                }

                foreach ($value as $val) {
                    $params[] = $this->toPlaceholder($val, $column_name);
                }

                $sql .= ' AND ' . $column . ' IN (' . $this->placeholders(count($value)) . ')';

            } else {

                $params[] = $this->toPlaceholder($value, $column_name);
                $sql .= ' AND ' . $column . ' = ?';

            }

        }

        // Only modify the query once all conditions are valid

        $this->joins[] = $sql;

        foreach ($params as $param) {
            $this->join_params[] = $param;
        }

        return $this;

    }

    /**
     * Add INNER JOIN clause to the query.
     *
     * Additional conditions are bound as parameters:
     *
     * - A null value checks for IS NULL
     * - An array value checks for IN
     * - Any other value checks for equality
     *
     * @param string $table
     * @param string $col1
     * @param string $col2
     * @param array<mixed> $conditions Additional conditions joined with AND, as column => value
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
     * Additional conditions are bound as parameters:
     *
     * - A null value checks for IS NULL
     * - An array value checks for IN
     * - Any other value checks for equality
     *
     * @param string $table
     * @param string $col1
     * @param string $col2
     * @param array<mixed> $conditions Additional conditions joined with AND, as column => value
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
     * Additional conditions are bound as parameters:
     *
     * - A null value checks for IS NULL
     * - An array value checks for IN
     * - Any other value checks for equality
     *
     * @param string $table
     * @param string $col1
     * @param string $col2
     * @param array<mixed> $conditions Additional conditions joined with AND, as column => value
     * @return self
     * @throws QueryException
     */
    public function rightJoin(string $table, string $col1, string $col2, array $conditions = []): self
    {
        return $this->addJoin('RIGHT', $table, $col1, $col2, $conditions);
    }

    /**
     * Returns a comma-separated list of placeholders.
     *
     * @param int $count
     * @return string
     */
    private function placeholders(int $count): string
    {
        return implode(',', array_fill(0, $count, '?'));
    }

    /**
     * Validate and quote a column, adding the table name if needed (support for joins).
     *
     * @param string $column
     * @param bool $allow_wildcard Allow "*" or "table.*"
     * @return string
     * @throws QueryException
     */
    private function qualify(string $column, bool $allow_wildcard = false): string
    {

        if (!str_contains($column, '.') && $this->table !== '') {
            $column = $this->table . '.' . $column;
        }

        return Identifier::quote($column, $allow_wildcard);

    }

    /**
     * Returns the SQL to extract a JSON value from a column.
     *
     * Each key of the path is quoted, so keys such as "0" are treated as object keys.
     *
     * @param string $column
     * @param string $path KEY->KEY
     * @return string
     * @throws QueryException
     */
    private function jsonExtract(string $column, string $path): string
    {

        $keys = [];

        foreach (explode('->', $path) as $key) {

            if (!preg_match(self::JSON_KEY_PATTERN, $key)) {
                throw new QueryException('Unable to build query: invalid JSON key (' . Identifier::describe($key) . ')');
            }

            $keys[] = '"' . $key . '"';

        }

        return $this->qualify($column) . "->>'$." . implode('.', $keys) . "'";

    }

    /**
     * Resolve a column, or raw expression, to SQL.
     *
     * Columns can contain JSON keys with the format of COLUMN->KEY.
     *
     * @param string|Raw $column
     * @param bool $allow_alias Allow aliases defined in select() to be used
     * @return string
     * @throws QueryException
     */
    private function resolveColumn(string|Raw $column, bool $allow_alias = false): string
    {

        if ($column instanceof Raw) {
            return $column->sql;
        }

        if ($allow_alias && isset($this->aliases[$column])) {
            return Identifier::quote($column);
        }

        if (str_contains($column, '->')) { // JSON
            [$name, $path] = explode('->', $column, 2);
            return $this->jsonExtract($name, $path);
        }

        return $this->qualify($column);

    }

    /**
     * Define column(s) to select.
     *
     * If the column type is JSON, keys from within the JSON string can be selected with the format of COLUMN->KEY.
     * The field will be returned as a multidimensional array.
     * JSON fields which do not exist are returned with a value of null.
     * If the whole JSON column is also selected, its value is kept, and each key is returned with the label COLUMN->KEY.
     * If JSON columns of different tables have the same name, keys are returned under the table and column name,
     * such as vendors.meta.
     *
     * Aliases can be used with the format of "column alias" or "column AS alias".
     * Aliases can then be used with groupBy() and orderBy(), but not where(), as MySQL does not allow it.
     *
     * "*" or "table.*" can be used to select all columns.
     * If no columns are selected, all columns will be returned.
     *
     * @param array<string|Raw>|string|Raw $columns
     * @return self
     * @throws QueryException
     */
    public function select(array|string|Raw $columns): self
    {

        if (!is_array($columns)) {
            $columns = [$columns];
        }

        $json_selected = false;

        foreach ($columns as $column) {

            if ($column instanceof Raw) {
                $this->columns[] = $column->sql;
                continue;
            }

            [$name, $alias] = Identifier::split($column); // Allow for spaces, such as with "... AS x"

            if (str_contains($name, '->')) { // JSON

                [$json_column, $path] = explode('->', $name, 2);

                $sql = $this->jsonExtract($json_column, $path);

                if ($alias === null) {

                    // The label includes the table, so it is unique even when columns of different tables have the same name

                    $qualified = str_contains($json_column, '.') || $this->table === '' ? $json_column : $this->table . '.' . $json_column;
                    $label = $qualified . '->' . $path;

                    $this->json_selections[$label] = [$qualified, explode('->', $path)];

                    $sql .= ' AS `' . $label . '`'; // Segments have been validated

                    $json_selected = true;

                }

            } else {

                $sql = $this->qualify($name, true);

            }

            if ($alias !== null) {
                $sql .= ' AS ' . Identifier::quote($alias);
                $this->aliases[$alias] = true;
            }

            $this->columns[] = $sql;

        }

        if ($json_selected) {
            $this->resolveJsonColumns();
        }

        return $this;

    }

    /**
     * Resolve the result column of each selected JSON key.
     *
     * Keys are nested under the column name, or under the table and column name (such as vendors.meta)
     * when JSON columns of different tables with the same name are selected.
     *
     * @return void
     */
    private function resolveJsonColumns(): void
    {

        $tables = []; // Column name => qualified columns

        foreach ($this->json_selections as [$qualified]) {
            $segments = explode('.', $qualified);
            $tables[end($segments)][$qualified] = true;
        }

        $this->json_columns = [];

        foreach ($this->json_selections as $label => [$qualified, $keys]) {

            $segments = explode('.', $qualified);
            $name = end($segments);
            $column = count($tables[$name]) > 1 ? $qualified : $name;

            $this->json_columns[$label] = [$column, $keys, $column . '->' . implode('->', $keys)];

        }

    }

    /**
     * Validate a value to be bound to a placeholder.
     *
     * @param mixed $value
     * @param string $column Used for exception messages
     * @return int|float|string|bool|null
     * @throws QueryException
     */
    private function toPlaceholder(mixed $value, string $column): int|float|string|bool|null
    {

        if ($value === null || is_scalar($value)) {
            return $value;
        }

        if ($value instanceof Stringable) {
            return (string)$value;
        }

        throw new QueryException('Unable to build query: invalid value for column (' . Identifier::describe($column) . ')');

    }

    /**
     * Escape the wildcard characters of a LIKE value, using "!" as the escape character.
     *
     * An explicit escape character is used, as the default (backslash)
     * is disabled by the NO_BACKSLASH_ESCAPES SQL mode.
     *
     * @param string $value
     * @return string
     */
    private function escapeLike(string $value): string
    {
        return str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $value);
    }

    /**
     * Returns the values of an IN condition.
     *
     * Accepts an array, a single value, or a string of comma-separated values
     * (which are trimmed, with empty values removed).
     *
     * @param mixed $value
     * @param string $column Used for exception messages
     * @return list<int|float|string|bool|null>
     * @throws QueryException
     */
    private function inValues(mixed $value, string $column): array
    {

        if (is_array($value)) {

            $values = array_values($value);

        } else if (!is_string($value) && !$value instanceof Stringable) {

            $values = [$value];

        } else {

            $values = [];

            foreach (explode(',', (string)$value) as $val) {

                $val = trim($val);

                if ($val !== '') {
                    $values[] = $val;
                }

            }

        }

        if (empty($values)) {
            throw new QueryException('Unable to build query: no values specified for column (' . Identifier::describe($column) . ')');
        }

        $placeholders = [];

        foreach ($values as $val) {
            $placeholders[] = $this->toPlaceholder($val, $column);
        }

        return $placeholders;

    }

    /**
     * Resolve an operator.
     *
     * @param Operator|string $operator
     * @param string $column Used for exception messages
     * @return Operator
     * @throws QueryException
     */
    private function toOperator(Operator|string $operator, string $column): Operator
    {

        if ($operator instanceof Operator) {
            return $operator;
        }

        return Operator::tryFrom($operator)
            ?? throw new QueryException('Unable to build query: invalid operator (' . Identifier::describe($operator) . ') for column (' . Identifier::describe($column) . ')');

    }

    /**
     * Resolve a condition.
     *
     * @param Condition|string $condition
     * @return Condition
     * @throws QueryException
     */
    private function toCondition(Condition|string $condition): Condition
    {

        if ($condition instanceof Condition) {
            return $condition;
        }

        return Condition::tryFrom($condition)
            ?? throw new QueryException('Unable to build query: invalid condition (' . Identifier::describe($condition) . ')');

    }

    /**
     * Add a condition to the WHERE clause.
     *
     * @param Condition $condition
     * @param string|Raw $column
     * @param Operator|string $operator
     * @param mixed $value
     * @return void
     * @throws QueryException
     */
    private function addCondition(Condition $condition, string|Raw $column, Operator|string $operator, mixed $value): void
    {

        $column_name = (string)$column; // Used for exception messages

        $operator = $this->toOperator($operator, $column_name);

        $column = $this->resolveColumn($column);

        $params = [];

        if (($comparison = $operator->comparison()) !== null) {

            if ($value === null && $operator === Operator::EQUALS) {

                $sql = $column . ' IS NULL';

            } else if ($value === null && $operator === Operator::DOES_NOT_EQUAL) {

                $sql = $column . ' IS NOT NULL';

            } else if ($value instanceof Raw) {

                $sql = $column . ' ' . $comparison . ' ' . $value->sql;

            } else {

                $params[] = $this->toPlaceholder($value, $column_name);
                $sql = $column . ' ' . $comparison . ' ?';

            }

        } else if (($like = $operator->like()) !== null) {

            [$negated, $case_sensitive, $prefix, $suffix] = $like;

            // A null value would match everything (LIKE '%%'), so it is not allowed

            if ($value === null) {
                throw new QueryException('Unable to build query: invalid value for operator (' . $operator->value . ') for column (' . Identifier::describe($column_name) . ')');
            }

            // CAST AS BINARY replaces the BINARY operator, which is deprecated as of MySQL 8.0.27

            $sql = ($case_sensitive ? 'CAST(' . $column . ' AS BINARY)' : $column)
                . ($negated ? ' NOT LIKE ' : ' LIKE ');

            if ($value instanceof Raw) {

                $sql .= $value->sql;

            } else {

                $params[] = $prefix . $this->escapeLike((string)$this->toPlaceholder($value, $column_name)) . $suffix;
                $sql .= "? ESCAPE '!'";

            }

        } else if ($operator === Operator::IN || $operator === Operator::NOT_IN) {

            $in = $operator === Operator::IN ? ' IN (' : ' NOT IN (';

            if ($value instanceof Raw) {

                $sql = $column . $in . $value->sql . ')';

            } else {

                $params = $this->inValues($value, $column_name);
                $sql = $column . $in . $this->placeholders(count($params)) . ')';

            }

        } else { // NULL or NOT_NULL

            $is_true = $value === true || $value === self::VALUE_TRUE;
            $is_false = $value === false || $value === self::VALUE_FALSE;

            if (!$is_true && !$is_false) {
                throw new QueryException('Unable to build query: invalid value for operator (' . $operator->value . ')');
            }

            $sql = $column . (($operator === Operator::NULL) === $is_true ? ' IS NULL' : ' IS NOT NULL');

        }

        $this->where[] = [self::WHERE_CONDITION, $condition->value, $sql];

        foreach ($params as $param) {
            $this->where_params[] = $param;
        }

    }

    /**
     * Adds a WHERE/AND WHERE clause to the query.
     *
     * If the column type is JSON, keys from within the JSON string can be searched with the format of COLUMN->KEY.
     * JSON fields which do not exist are treated as null.
     *
     * The operator can be an Operator enum, or its string value:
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
     * The in and !in operators accept an array, a single value, or a string of comma-separated values.
     * Comma-separated values are trimmed, and empty values are removed.
     * A QueryException is thrown if there are no values.
     *
     * The "null" and "!null" operators accept one of two values: "true" and "false" (or a boolean).
     * The VALUE_* constants can be used for this purpose.
     *
     * The eq and !eq operators with a null value will check for IS NULL and IS NOT NULL.
     *
     * Wildcard characters (% and _) within a value used with the starts with, ends with and has operators
     * are matched literally. A QueryException is thrown if their value is null, as it would match everything.
     *
     * The starts with, ends with and has operators compare binary values, so they are case-sensitive.
     * The case-insensitive versions (isw, iew and ihas) use the collation of the column,
     * so they are only case-insensitive when the column uses a case-insensitive collation
     * (such as utf8mb4_0900_ai_ci, the MySQL default).
     * These operators cannot use an index for case-sensitive matching
     * unless the column already uses a binary collation (such as utf8mb4_bin).
     *
     * The column and value can be a raw expression, such as a MySQL function, by using raw().
     * Raw expressions are injected into the query as-is, so they must never contain user input.
     * Any other value is bound as a parameter, even if it looks like a function.
     *
     * @param string|Raw $column
     * @param Operator|string $operator
     * @param mixed $value
     * @return self
     * @throws QueryException
     */
    public function where(string|Raw $column, Operator|string $operator, mixed $value): self
    {
        $this->addCondition(Condition::AND, $column, $operator, $value);
        return $this;
    }

    /**
     * Adds an OR/AND OR clause to the query.
     *
     * See where().
     *
     * @param string|Raw $column
     * @param Operator|string $operator
     * @param mixed $value
     * @return self
     * @throws QueryException
     */
    public function orWhere(string|Raw $column, Operator|string $operator, mixed $value): self
    {
        $this->addCondition(Condition::OR, $column, $operator, $value);
        return $this;
    }

    /**
     * Start new clause with opening parentheses.
     *
     * The condition must be a Condition enum, or one of AND or OR.
     * When the group is the first item of the WHERE clause or of another group, the condition is not used.
     *
     * Every group must contain at least one condition, and must be ended with endGroup().
     * Otherwise, a QueryException is thrown.
     *
     * @param Condition|string $condition AND/OR
     * @return self
     * @throws QueryException
     */
    public function startGroup(Condition|string $condition): self
    {

        $this->where[] = [self::WHERE_OPEN, $this->toCondition($condition)->value, ''];
        $this->group_depth++;

        return $this;

    }

    /**
     * End clause with closing parentheses.
     *
     * @return self
     * @throws QueryException If there is no group to end, or the group has no conditions
     */
    public function endGroup(): self
    {

        if ($this->group_depth === 0) {
            throw new QueryException('Unable to build query: no group to end');
        }

        $last = end($this->where);

        if ($last !== false && $last[0] === self::WHERE_OPEN) {
            throw new QueryException('Unable to build query: group has no conditions');
        }

        $this->where[] = [self::WHERE_CLOSE, '', ''];
        $this->group_depth--;

        return $this;

    }

    /**
     * Adds a GROUP BY clause.
     *
     * Aliases defined in select() can be used.
     *
     * @param array<string|Raw> $columns Columns, or raw expressions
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
            $groups[] = $this->resolveColumn($column, true);
        }

        $this->group_by = ' GROUP BY ' . implode(', ', $groups);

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
     * Aliases defined in select() can be used.
     *
     * Raw expressions will be ordered ascending.
     *
     * @param array<string|Raw> $columns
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

                    $column = substr($column, 1);
                    $direction = ' DESC';

                } else {

                    /*
                     * The + character may have been interpreted as a space if the URL
                     * was not encoded. Therefore, spaces must be trimmed from this string.
                     */

                    $column = ltrim(ltrim($column, '+'), ' ');

                }

            }

            $sorts[] = $this->resolveColumn($column, true) . $direction;

        }

        $this->order_by = ' ORDER BY ' . implode(', ', $sorts);

        return $this;

    }

    /**
     * Adds an ORDER BY RAND() clause.
     *
     * NOTE: MySQL must read and sort every matching row to do this,
     * so it should be avoided with large tables.
     *
     * @return self
     */
    public function orderByRand(): self
    {
        $this->order_by = ' ORDER BY RAND()';
        return $this;
    }

    /**
     * Adds a LIMIT clause.
     *
     * @param int $limit Must not be negative
     * @return self
     * @throws QueryException
     */
    public function limit(int $limit): self
    {

        if ($limit < 0) {
            throw new QueryException('Unable to build query: limit must not be negative');
        }

        $this->limit = $limit;

        return $this;

    }

    /**
     * Adds an OFFSET clause.
     *
     * A limit must also be defined, or a QueryException is thrown when the query is built.
     *
     * @param int $offset Must not be negative
     * @return self
     * @throws QueryException
     */
    public function offset(int $offset): self
    {

        if ($offset < 0) {
            throw new QueryException('Unable to build query: offset must not be negative');
        }

        $this->offset = $offset;

        return $this;

    }

    /**
     * Build the WHERE clause.
     *
     * @return string
     * @throws QueryException
     */
    private function buildWhere(): string
    {

        if ($this->group_depth !== 0) {
            throw new QueryException('Unable to build query: group was not ended');
        }

        if (empty($this->where)) {
            return '';
        }

        $sql = '';
        $first = true; // First item of the clause or a group, which has no condition

        foreach ($this->where as [$type, $condition, $condition_sql]) {

            if ($type === self::WHERE_CLOSE) {
                $sql .= ')';
                $first = false;
                continue;
            }

            $sql .= ($first ? '' : ' ' . $condition . ' ') . ($type === self::WHERE_OPEN ? '(' : $condition_sql);
            $first = $type === self::WHERE_OPEN;

        }

        return ' WHERE ' . $sql;

    }

    /**
     * Build the FROM, JOIN and WHERE clauses.
     *
     * @return string
     * @throws QueryException
     */
    private function buildConditions(): string
    {

        if ($this->from === '') {
            throw new QueryException('Unable to build query: no table specified');
        }

        return $this->from . implode('', $this->joins) . $this->buildWhere();

    }

    /**
     * Build the query.
     *
     * @return string
     * @throws QueryException
     */
    private function build(): string
    {

        if ($this->offset !== null && $this->limit === null) {
            throw new QueryException('Unable to build query: offset requires a limit');
        }

        return 'SELECT ' . ($this->distinct ? 'DISTINCT ' : '')
            . (empty($this->columns) ? '*' : implode(', ', $this->columns))
            . $this->buildConditions()
            . $this->group_by
            . $this->order_by
            . ($this->limit === null ? '' : ' LIMIT ' . $this->limit)
            . ($this->offset === null ? '' : ' OFFSET ' . $this->offset);

    }

    /**
     * Returns the query as currently built, optionally with its parameters inserted.
     *
     * Including parameters is for debugging purposes only, and the result should never be executed.
     * Placeholders within quoted strings and identifiers (such as '12:30') are not replaced.
     *
     * @param bool $include_parameters Insert parameters into the query
     * @return string
     * @throws QueryException
     */
    public function toSql(bool $include_parameters = false): string
    {

        if ($include_parameters) {
            return Interpolator::interpolate($this->pdo, $this->build(), $this->getParameters());
        }

        return $this->build();

    }

    /**
     * Returns all query parameters, in the order they appear in the query.
     *
     * @return list<mixed>
     */
    public function getParameters(): array
    {
        return [...$this->join_params, ...$this->where_params];
    }

    /**
     * Prepare and execute a query.
     *
     * @param string $query
     * @return PDOStatement
     * @throws QueryException
     */
    private function execute(string $query): PDOStatement
    {
        return Executor::execute($this->pdo, $query, $this->getParameters(), $this->on_execute);
    }

    /**
     * Nest the selected JSON keys of a row.
     *
     * If the whole JSON column was also selected, the key is kept under its own label (COLUMN->KEY),
     * so the column's value is not replaced.
     *
     * @param array<mixed> $row
     * @return array<mixed>
     */
    private function formatRow(array $row): array
    {

        foreach ($this->json_columns as $label => [$column, $keys, $result_label]) {

            if (!array_key_exists($label, $row)) {
                continue;
            }

            $value = $row[$label];

            unset($row[$label]);

            if (array_key_exists($column, $row) && !is_array($row[$column])) { // The whole JSON column was selected
                $row[$result_label] = $value;
                continue;
            }

            // A reference is used to create and set each level in place, which is faster than copying arrays

            $tree = isset($row[$column]) && is_array($row[$column]) ? $row[$column] : [];

            $ref = &$tree;

            foreach ($keys as $key) {

                if (!isset($ref[$key]) || !is_array($ref[$key])) {
                    $ref[$key] = [];
                }

                $ref = &$ref[$key];

            }

            $ref = $value;

            unset($ref);

            $row[$column] = $tree;

        }

        return $row;

    }

    /**
     * Get the result set from a table.
     *
     * @return list<array<mixed>>
     * @throws QueryException
     */
    public function get(): array
    {

        $rows = Executor::fetch($this->execute($this->build()), fn(PDOStatement $stmt): array => $stmt->fetchAll(PDO::FETCH_ASSOC));

        if (empty($this->json_columns)) {
            return $rows;
        }

        // Mapping is done natively, which is faster than looping through each row
        return array_map($this->formatRow(...), $rows);

    }

    /**
     * Get the result set from a table, one row at a time as a Generator.
     *
     * NOTE: To avoid buffering the entire result set in memory,
     * the PDO connection must be created with Pdo\Mysql::ATTR_USE_BUFFERED_QUERY set to false.
     *
     * @return Generator<int, array<mixed>>
     * @throws QueryException
     */
    public function cursor(): Generator
    {

        $stmt = $this->execute($this->build());
        $format = !empty($this->json_columns);

        // The statement is released when all rows have been fetched, the Generator is destroyed, or fetching fails

        try {

            while (true) {

                try {
                    $row = $stmt->fetch(PDO::FETCH_ASSOC);
                } catch (PDOException $e) {
                    throw Executor::wrap($e);
                }

                if (!is_array($row)) {
                    break;
                }

                yield $format ? $this->formatRow($row) : $row;

            }

        } finally {

            $stmt->closeCursor();

        }

    }

    /**
     * Get a single row from a table, or false if not existing.
     *
     * @return array<mixed>|false
     * @throws QueryException
     */
    public function row(): array|false
    {

        $row = Executor::fetch($this->execute($this->build()), fn(PDOStatement $stmt): mixed => $stmt->fetch(PDO::FETCH_ASSOC));

        if (!is_array($row)) {
            return false;
        }

        return empty($this->json_columns) ? $row : $this->formatRow($row);

    }

    /**
     * Get a single column of a single row of a table, or false if not existing.
     * If more than one field was defined by select(), the first field will be returned.
     *
     * @return mixed
     * @throws QueryException
     */
    public function single(): mixed
    {
        return Executor::fetch($this->execute($this->build()), fn(PDOStatement $stmt): mixed => $stmt->fetchColumn());
    }

    /**
     * Return calculation of an aggregate function.
     *
     * Available aggregate functions are:
     *
     * - AVG
     * - AVG_DISTINCT
     * - COUNT
     * - COUNT_DISTINCT
     * - MAX
     * - MIN
     * - SUM
     * - SUM_DISTINCT
     *
     * The aggregate can be an Aggregate enum, or its string value.
     *
     * The query's ORDER BY, LIMIT and OFFSET clauses are not used,
     * and a QueryException is thrown if the query has a GROUP BY clause or uses distinct().
     * To aggregate distinct values, use AVG_DISTINCT, COUNT_DISTINCT or SUM_DISTINCT.
     *
     * The value is returned as provided by the database, so no precision is lost.
     * MySQL returns COUNT as an integer, and SUM and AVG of exact values (such as DECIMAL or INT columns) as a string.
     * Null is returned when there are no values, such as the SUM of no rows.
     *
     * @param Aggregate|string $aggregate Aggregate enum, or its string value
     * @param string $column "*" can only be used with COUNT
     * @return int|float|string|null Null when there are no values
     * @throws QueryException
     */
    public function aggregate(Aggregate|string $aggregate, string $column = '*'): int|float|string|null
    {

        if (!$aggregate instanceof Aggregate) {
            $aggregate = Aggregate::tryFrom($aggregate)
                ?? throw new QueryException('Unable to build query: invalid aggregate (' . Identifier::describe($aggregate) . ')');
        }

        if ($this->group_by !== '') {
            throw new QueryException('Unable to build query: aggregate cannot be used with groupBy');
        }

        if ($this->distinct) {
            throw new QueryException('Unable to build query: aggregate cannot be used with distinct (use a DISTINCT aggregate instead)');
        }

        if ($column === '*' && $aggregate !== Aggregate::COUNT) {
            throw new QueryException('Unable to build query: aggregate (' . $aggregate->value . ') requires a column');
        }

        $query = 'SELECT ' . $aggregate->toSql($column === '*' ? '*' : $this->resolveColumn($column))
            . $this->buildConditions();

        $value = Executor::fetch($this->execute($query), fn(PDOStatement $stmt): mixed => $stmt->fetchColumn());

        return $value === false ? null : $value;

    }

}
