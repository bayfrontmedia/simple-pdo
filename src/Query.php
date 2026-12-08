<?php /** @noinspection PhpUnused */

namespace Bayfront\SimplePdo;

use Bayfront\ArrayHelpers\Arr;
use Bayfront\SimplePdo\Exceptions\QueryException;
use Closure;
use Generator;
use PDO;
use PDOException;
use PDOStatement;
use Stringable;

class Query
{

    protected PDO $pdo; // Instance

    private ?Closure $on_execute;

    private bool $strict;

    private static bool $strict_default = false;

    /**
     * Constructor.
     *
     * Use Db::table() to create a query which records its duration in the Db instance.
     *
     * @param PDO $pdo
     * @param callable|null $on_execute (Receives the duration in seconds (float) of each executed query)
     */
    public function __construct(PDO $pdo, ?callable $on_execute = null)
    {
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION); // Throw exceptions
        $this->pdo = $pdo;
        $this->on_execute = $on_execute === null ? null : Closure::fromCallable($on_execute);
        $this->strict = self::$strict_default;
    }

    /*
     * $query array keys
     */
    private const QUERY_FROM = 'from';
    private const QUERY_DISTINCT = 'distinct';
    private const QUERY_INNER_JOIN = 'inner_join';
    private const QUERY_LEFT_JOIN = 'left_join';
    private const QUERY_RIGHT_JOIN = 'right_join';
    private const QUERY_COLUMNS = 'columns';
    private const QUERY_WHERE = 'where';
    private const QUERY_GROUP = 'group';
    private const QUERY_SORT = 'sort';
    private const QUERY_LIMIT = 'limit';
    private const QUERY_OFFSET = 'offset';

    private array $query = [];

    private array $placeholders = []; // WHERE clause parameters

    private array $join_placeholders = [ // JOIN clause parameters, by type (in the order they appear in the query)
        self::QUERY_INNER_JOIN => [],
        self::QUERY_LEFT_JOIN => [],
        self::QUERY_RIGHT_JOIN => []
    ];

    private string $table = ''; // Table name (or alias) used to prefix columns

    private array $aliases = []; // Aliases defined in select(), which are not prefixed by orderBy() in strict mode

    private bool $has_json = false; // Whether a selected column may return JSON keys which need to be formatted

    private ?string $error = null; // First invalid identifier found in strict mode by a method which does not throw exceptions

    /*
     * |--------------------------------------------------------------------------
     * | Configuration
     * |--------------------------------------------------------------------------
     */

    /**
     * Enable or disable strict mode for this query.
     *
     * In strict mode:
     *
     * - Values passed to where() and orWhere() are always bound as parameters.
     *   Strings which look like MySQL functions are not injected into the query; use Query::raw() instead.
     * - Table and column names must be valid identifiers (letters, numbers, _ and $, not starting with a number,
     *   with . separating the table from the column). An invalid column passed to where() or orWhere()
     *   throws a QueryException. Any other invalid table or column (such as in select() or orderBy())
     *   throws a PDOException when the query is executed, as the methods used to build it do not throw exceptions.
     *   JSON keys (COLUMN->KEY) and aliases ("column AS alias") are still supported.
     *   Functions and expressions in column positions must use Query::raw().
     * - When the query is executed, integer and boolean parameters are bound as integers and null as null,
     *   instead of binding all parameters as strings. Comparing a string column to an integer
     *   (such as where('code', 'eq', 0)) then uses a numeric comparison in MySQL, so pass strings for string columns.
     *
     * Strict mode matches the behavior of Simple PDO v6, and is recommended when any part of a query
     * (such as a column, sort order or value) may come from user input.
     *
     * Strict mode must be enabled before building the query, as previously added clauses are not validated.
     *
     * @param bool $strict
     * @return self
     */
    public function strict(bool $strict = true): self
    {
        $this->strict = $strict;
        return $this;
    }

    /**
     * Is strict mode enabled for this query?
     *
     * @return bool
     */
    public function isStrict(): bool
    {
        return $this->strict;
    }

    /**
     * Set whether strict mode is enabled by default for all subsequently created queries,
     * including those created by Db::table().
     *
     * See strict().
     *
     * @param bool $strict
     * @return void
     */
    public static function setStrictDefault(bool $strict): void
    {
        self::$strict_default = $strict;
    }

    /**
     * Clear all query data so the instance can be used to build a new query.
     *
     * Strict mode and the $on_execute callback are kept.
     * To reuse a partially built query, use "clone" instead.
     *
     * @return self
     */
    public function reset(): self
    {
        $this->query = [];
        $this->placeholders = [];
        $this->join_placeholders = [
            self::QUERY_INNER_JOIN => [],
            self::QUERY_LEFT_JOIN => [],
            self::QUERY_RIGHT_JOIN => []
        ];
        $this->table = '';
        $this->aliases = [];
        $this->has_json = false;
        $this->error = null;
        return $this;
    }

    /**
     * Mark a string as a raw SQL expression, such as a MySQL function (e.g. NOW()).
     *
     * It will be injected into the query as-is, so it must NEVER contain user input.
     *
     * Can be used as a column in select(), groupBy() and orderBy() (within the array of columns),
     * as the value of where() and orWhere(), and as a value of join conditions.
     *
     * @param string $sql
     * @return Raw
     */
    public static function raw(string $sql): Raw
    {
        return new Raw($sql);
    }

    /*
     * |--------------------------------------------------------------------------
     * | Identifiers
     * |--------------------------------------------------------------------------
     */

    private const IDENTIFIER = '[A-Za-z_$][A-Za-z0-9_$]*';
    private const JSON_KEYS = '(?:->[A-Za-z0-9_$]+)*';

    /**
     * Returns a shortened version of a value for use in an exception message,
     * with characters which could be used for markup replaced.
     *
     * @param string $value
     * @return string
     */
    private static function describe(string $value): string
    {

        if (strlen($value) > 64) {
            $value = substr($value, 0, 64) . '...';
        }

        return (string)preg_replace('/[^A-Za-z0-9_$.\-> *+]/', '?', $value);

    }

    /**
     * Validate a value against a pattern in strict mode.
     *
     * @param string $value
     * @param string $pattern
     * @param string $type
     * @return string|null (Error message, or null if valid)
     */
    private function validate(string $value, string $pattern, string $type): ?string
    {

        if ($this->strict && preg_match($pattern, $value) !== 1) {
            return 'Unable to build query: invalid ' . $type . ' (' . self::describe($value) . ')';
        }

        return null;

    }

    /**
     * Record the first error of a method which does not throw exceptions,
     * which is thrown as a PDOException when the query is executed.
     *
     * @param string|null $error
     * @return void
     */
    private function defer(?string $error): void
    {

        if ($error !== null && $this->error === null) {
            $this->error = $error;
        }

    }

    /**
     * Validate a table name, with an optional alias.
     *
     * @param string $table
     * @return string|null (Error message, or null if valid)
     */
    private function validateTable(string $table): ?string
    {
        return $this->validate($table, '/^' . self::IDENTIFIER . '(?:\.' . self::IDENTIFIER . ')?(?:\s+(?:AS\s+)?' . self::IDENTIFIER . ')?$/i', 'table');
    }

    /**
     * Validate a column name, which may include a table name and JSON keys.
     *
     * @param string $column
     * @return string|null (Error message, or null if valid)
     */
    private function validateColumn(string $column): ?string
    {

        if (isset($this->aliases[$column])) {
            return null;
        }

        return $this->validate($column, '/^' . self::IDENTIFIER . '(?:\.' . self::IDENTIFIER . ')?' . self::JSON_KEYS . '$/', 'column');

    }

    /*
     * |--------------------------------------------------------------------------
     * | Build query
     * |--------------------------------------------------------------------------
     */

    /**
     * Define the table to query.
     *
     * An alias can be used with the format of "table alias" or "table AS alias",
     * in which case columns without a table name are prefixed with the alias.
     *
     * @param string $table
     * @return self
     */
    public function table(string $table): self
    {

        $table = trim($table);

        $this->defer($this->validateTable($table));

        $this->query[self::QUERY_FROM] = ' FROM ' . $table;

        if (preg_match('/^(\S+)\s+(?:AS\s+)?(\S+)$/i', $table, $matches) === 1) { // Alias
            $this->table = $matches[2];
        } else {
            $this->table = $table;
        }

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
     * @param string $key
     * @param string $type
     * @param string $table
     * @param string $col1
     * @param string $col2
     * @param array $conditions
     * @return self
     */
    private function addJoin(string $key, string $type, string $table, string $col1, string $col2, array $conditions): self
    {

        $this->defer($this->validateTable($table));
        $this->defer($this->validateColumn($col1));
        $this->defer($this->validateColumn($col2));

        $sql = ' ' . $type . ' JOIN ' . $table . ' ON ' . $col1 . ' = ' . $col2;

        $params = [];

        foreach ($conditions as $column => $value) {

            $column = (string)$column;

            $this->defer($this->validateColumn($column));

            if ($value instanceof Raw) {

                $sql .= ' AND ' . $column . ' = ' . $value;

            } else if ($value === null) {

                $sql .= ' AND ' . $column . ' IS NULL';

            } else if (is_array($value)) {

                if (empty($value)) { // No values can match

                    $sql .= ' AND 0 = 1';

                } else {

                    foreach ($value as $val) {
                        $params[] = is_bool($val) ? (int)$val : $val;
                    }

                    $sql .= ' AND ' . $column . ' IN (' . implode(',', array_fill(0, count($value), '?')) . ')';

                }

            } else {

                $params[] = is_bool($value) ? (int)$value : $value;
                $sql .= ' AND ' . $column . ' = ?';

            }

        }

        $this->query[$key][] = $sql;

        foreach ($params as $param) {
            $this->join_placeholders[$key][] = $param;
        }

        return $this;

    }

    /**
     * Add INNER JOIN clause to the query.
     *
     * Additional conditions (joined with AND, as column => value) are bound as parameters:
     *
     * - A null value checks for IS NULL
     * - An array value checks for IN (an empty array matches no rows)
     * - A Raw value is injected as-is
     * - Any other value checks for equality
     *
     * @param string $table
     * @param string $col1
     * @param string $col2
     * @param array $conditions (Additional conditions joined with AND, as column => value)
     * @return self
     */
    public function innerJoin(string $table, string $col1, string $col2, array $conditions = []): self
    {
        return $this->addJoin(self::QUERY_INNER_JOIN, 'INNER', $table, $col1, $col2, $conditions);
    }

    /**
     * Add LEFT JOIN clause to the query.
     *
     * See innerJoin() for additional conditions.
     *
     * @param string $table
     * @param string $col1
     * @param string $col2
     * @param array $conditions (Additional conditions joined with AND, as column => value)
     * @return self
     */
    public function leftJoin(string $table, string $col1, string $col2, array $conditions = []): self
    {
        return $this->addJoin(self::QUERY_LEFT_JOIN, 'LEFT', $table, $col1, $col2, $conditions);
    }

    /**
     * Add RIGHT JOIN clause to the query.
     *
     * See innerJoin() for additional conditions.
     *
     * @param string $table
     * @param string $col1
     * @param string $col2
     * @param array $conditions (Additional conditions joined with AND, as column => value)
     * @return self
     */
    public function rightJoin(string $table, string $col1, string $col2, array $conditions = []): self
    {
        return $this->addJoin(self::QUERY_RIGHT_JOIN, 'RIGHT', $table, $col1, $col2, $conditions);
    }

    /**
     * Record the alias of a selected column, if any.
     *
     * @param string $column
     * @return void
     */
    private function recordAlias(string $column): void
    {

        if (preg_match('/\s(?:AS\s+)?(' . self::IDENTIFIER . ')\s*$/i', $column, $matches) === 1) {
            $this->aliases[$matches[1]] = true;
        }

    }

    /**
     * Add a column to select.
     *
     * @param string $column
     * @return void
     */
    private function addColumn(string $column): void
    {

        if (str_contains($column, "->>'$.")) { // JSON keys are formatted by formatResult()
            $this->has_json = true;
        }

        $this->query[self::QUERY_COLUMNS][] = $column;

    }

    /**
     * Define column(s) to select.
     *
     * If the column type is JSON, keys from within the JSON string can be selected with the format of COLUMN->KEY.
     * The field will be returned as a multidimensional array.
     * JSON fields which do not exist are returned with a value of null.
     *
     * An alias can be used with the format of "column AS alias", and can be used by orderBy().
     *
     * Raw expressions can be selected by including a Raw instance in the array of columns
     * (see Query::raw()).
     *
     * If no columns are selected, all columns will be selected.
     *
     * @param array|string $columns
     * @return self
     */
    public function select(array|string $columns): self
    {

        foreach ((array)$columns as $column) {

            if ($column instanceof Raw) {
                $this->recordAlias((string)$column);
                $this->addColumn((string)$column);
                continue;
            }

            $column = (string)$column;

            $this->defer($this->validate($column, '/^(?:\*|' . self::IDENTIFIER . '\.\*|' . self::IDENTIFIER . '(?:\.' . self::IDENTIFIER . ')?' . self::JSON_KEYS
                . '(?:\s+(?:AS\s+)?' . self::IDENTIFIER . ')?)$/i', 'column'));

            $this->recordAlias($column);

            if (!str_contains($column, '.') && $this->table !== '') { // Support for joins
                $column = $this->table . '.' . $column;
            }

            if (str_contains($column, '->')) { // JSON

                $column_parts = explode(' ', $column, 2); // Allow for spaces, such as with "... AS x"

                $json = explode('->', $column_parts[0], 2);

                $column = $json[0] . "->>'$." . str_replace('->', '.', $json[1]) . "'";

                if (isset($column_parts[1])) {
                    $column = $column . " " . $column_parts[1];
                }

            }

            $this->addColumn($column);

        }

        return $this;

    }

    /*
     * MySQL functions which may be detected in where() values (when not in strict mode).
     * See: https://dev.mysql.com/doc/refman/8.0/en/built-in-function-reference.html
     */
    private const MYSQL_FUNCTIONS = [
        'ABS',
        'ADDDATE',
        'ADDTIME',
        'AVG',
        'BIN',
        'BIN_TO_UUID',
        'CAST',
        'CEIL',
        'CEILING',
        'CONVERT',
        'CONVERT_TZ',
        'COUNT',
        'CURDATE',
        'CURRENT_DATE',
        'CURRENT_TIME',
        'CURRENT_TIMESTAMP',
        'CURTIME',
        'DATE',
        'DATE_ADD',
        'DATE_FORMAT',
        'DATE_SUB',
        'DATEDIFF',
        'EXTRACT',
        'FLOOR',
        'FORMAT',
        'GREATEST',
        'HEX',
        'IN',
        'JSON_CONTAINS',
        'JSON_CONTAINS_PATH',
        'JSON_EXTRACT',
        'JSON_INSERT',
        'JSON_REMOVE',
        'JSON_SEARCH',
        'JSON_SET',
        'MATCH',
        'MAX',
        'MD5',
        'NOW',
        'RAND',
        'ROUND',
        'SUM',
        'TIME',
        'TIME_FORMAT',
        'TIME_TO_SEC',
        'TIMEDIFF',
        'TIMESTAMP',
        'TIMESTAMPADD',
        'TIMESTAMPDIFF',
        'UUID',
        'UUID_SHORT',
        'UUID_TO_BIN'
    ];

    private static ?string $function_pattern = null;

    /**
     * Returns the pattern used to detect a MySQL function.
     *
     * A value is only treated as a function when the entire value is a single call to one of the
     * MYSQL_FUNCTIONS, whose arguments consist only of nested calls to those functions, column names,
     * numbers, simple quoted strings (without escaped quotes) and keywords (such as "INTERVAL 1 DAY" or "AS CHAR").
     * Operators, comments, subqueries and anything following the call are not allowed.
     *
     * @return string
     */
    private static function functionPattern(): string
    {

        if (self::$function_pattern === null) {

            $names = implode('|', array_map(function (string $name): string {
                return preg_quote($name, '/');
            }, self::MYSQL_FUNCTIONS));

            self::$function_pattern = '/^(?&call)(?:\s+AGAINST\s*\(\s*(?&args)\s*\))?\s*$'
                . '(?(DEFINE)'
                . '(?<call>(?:' . $names . ')\((?:\s*(?&args))?\s*\))'
                . '(?<args>(?&arg)(?:\s*,\s*(?&arg))*)'
                . '(?<arg>(?&tok)(?:\s+(?&tok))*)'
                . '(?<tok>(?&call)'
                . '|\'[^\'\\\\]*\''
                . '|"[^"\\\\]*"'
                . '|`[^`]*`'
                . '|-?\d+(?:\.\d+)?'
                . '|\*'
                . '|(?!(?:SELECT|UNION|INTO|SLEEP|BENCHMARK)\b)[A-Z_$][A-Z0-9_$]*(?:\.(?:[A-Z_$][A-Z0-9_$]*|\*))*)'
                . ')/i';

        }

        return self::$function_pattern;

    }

    /**
     * Is value a MySQL function?
     *
     * @param mixed $value
     * @return bool
     */
    private function is_function(mixed $value): bool
    {

        if (!is_string($value) || strlen($value) > 1000) {
            return false;
        }

        return preg_match(self::functionPattern(), $value) === 1;

    }

    /**
     * Is value to be injected into the query as-is?
     *
     * @param mixed $value
     * @return bool
     */
    private function isExpression(mixed $value): bool
    {
        return $value instanceof Raw || (!$this->strict && $this->is_function($value));
    }

    /**
     * Parse column.
     *
     * @param string $column
     * @return string
     */
    private function parseConditionColumn(string $column): string
    {

        if (!str_contains($column, '.') && $this->table !== '') { // Support for joins

            $exp = explode('(', $column, 2); // Support for functions

            if (isset($exp[1])) {
                $column = $exp[0] . '(' . $this->table . '.' . $exp[1];
            } else {
                $column = $this->table . '.' . $column;
            }

        }

        if (str_contains($column, '->')) { // JSON

            $json = explode('->', $column, 2);
            $column = $json[0] . "->>'$." . str_replace('->', '.', $json[1]) . "'";

        }

        return $column;

    }

    /*
     * Operators
     */
    public const OPERATOR_EQUALS = 'eq';
    public const OPERATOR_DOES_NOT_EQUAL = '!eq';
    public const OPERATOR_LESS_THAN = 'lt';
    public const OPERATOR_GREATER_THAN = 'gt';
    public const OPERATOR_LESS_THAN_OR_EQUAL = 'le';
    public const OPERATOR_GREATER_THAN_OR_EQUAL = 'ge';
    public const OPERATOR_STARTS_WITH = 'sw';
    public const OPERATOR_DOES_NOT_START_WITH = '!sw';
    public const OPERATOR_STARTS_WITH_INSENSITIVE = 'isw';
    public const OPERATOR_DOES_NOT_START_WITH_INSENSITIVE = '!isw';
    public const OPERATOR_ENDS_WITH = 'ew';
    public const OPERATOR_DOES_NOT_END_WITH = '!ew';
    public const OPERATOR_ENDS_WITH_INSENSITIVE = 'iew';
    public const OPERATOR_DOES_NOT_END_WITH_INSENSITIVE = '!iew';
    public const OPERATOR_HAS = 'has';
    public const OPERATOR_DOES_NOT_HAVE = '!has';
    public const OPERATOR_HAS_INSENSITIVE = 'ihas';
    public const OPERATOR_DOES_NOT_HAVE_INSENSITIVE = '!ihas';
    public const OPERATOR_IN = 'in';
    public const OPERATOR_NOT_IN = '!in';
    public const OPERATOR_NULL = 'null';
    public const OPERATOR_NOT_NULL = '!null';

    public const VALUE_TRUE = 'true';
    public const VALUE_FALSE = 'false';

    public const CONDITION_AND = 'AND';
    public const CONDITION_OR = 'OR';

    private const OPERATORS = [
        self::OPERATOR_EQUALS,
        self::OPERATOR_DOES_NOT_EQUAL,
        self::OPERATOR_LESS_THAN,
        self::OPERATOR_GREATER_THAN,
        self::OPERATOR_LESS_THAN_OR_EQUAL,
        self::OPERATOR_GREATER_THAN_OR_EQUAL,
        self::OPERATOR_STARTS_WITH,
        self::OPERATOR_DOES_NOT_START_WITH,
        self::OPERATOR_STARTS_WITH_INSENSITIVE,
        self::OPERATOR_DOES_NOT_START_WITH_INSENSITIVE,
        self::OPERATOR_ENDS_WITH,
        self::OPERATOR_DOES_NOT_END_WITH,
        self::OPERATOR_ENDS_WITH_INSENSITIVE,
        self::OPERATOR_DOES_NOT_END_WITH_INSENSITIVE,
        self::OPERATOR_HAS,
        self::OPERATOR_DOES_NOT_HAVE,
        self::OPERATOR_HAS_INSENSITIVE,
        self::OPERATOR_DOES_NOT_HAVE_INSENSITIVE,
        self::OPERATOR_IN,
        self::OPERATOR_NOT_IN,
        self::OPERATOR_NULL,
        self::OPERATOR_NOT_NULL
    ];

    // LIKE operators => [prefix, suffix, case-sensitive, negated]
    private const LIKE_OPERATORS = [
        self::OPERATOR_STARTS_WITH => ['', '%', true, false],
        self::OPERATOR_DOES_NOT_START_WITH => ['', '%', true, true],
        self::OPERATOR_STARTS_WITH_INSENSITIVE => ['', '%', false, false],
        self::OPERATOR_DOES_NOT_START_WITH_INSENSITIVE => ['', '%', false, true],
        self::OPERATOR_ENDS_WITH => ['%', '', true, false],
        self::OPERATOR_DOES_NOT_END_WITH => ['%', '', true, true],
        self::OPERATOR_ENDS_WITH_INSENSITIVE => ['%', '', false, false],
        self::OPERATOR_DOES_NOT_END_WITH_INSENSITIVE => ['%', '', false, true],
        self::OPERATOR_HAS => ['%', '%', true, false],
        self::OPERATOR_DOES_NOT_HAVE => ['%', '%', true, true],
        self::OPERATOR_HAS_INSENSITIVE => ['%', '%', false, false],
        self::OPERATOR_DOES_NOT_HAVE_INSENSITIVE => ['%', '%', false, true]
    ];

    // Comparison operators => SQL
    private const COMPARISON_OPERATORS = [
        self::OPERATOR_EQUALS => '=',
        self::OPERATOR_DOES_NOT_EQUAL => '!=',
        self::OPERATOR_LESS_THAN => '<',
        self::OPERATOR_GREATER_THAN => '>',
        self::OPERATOR_LESS_THAN_OR_EQUAL => '<=',
        self::OPERATOR_GREATER_THAN_OR_EQUAL => '>='
    ];

    /**
     * Ensure the type of a condition's value can be used with its operator.
     *
     * Raw values, scalars and Stringable objects can be used with any operator, except:
     *
     * - null cannot be used with the LIKE, in and !in operators (it would match every or no row)
     * - Arrays can only be used with the in and !in operators
     *
     * The null and !null operators validate their value separately.
     *
     * @param string $column
     * @param string $operator
     * @param mixed $value
     * @return void
     * @throws QueryException
     */
    private function validateValue(string $column, string $operator, mixed $value): void
    {

        if ($value instanceof Raw || $operator === self::OPERATOR_NULL || $operator === self::OPERATOR_NOT_NULL) {
            return;
        }

        $is_in = $operator === self::OPERATOR_IN || $operator === self::OPERATOR_NOT_IN;

        if (($value === null && ($is_in || isset(self::LIKE_OPERATORS[$operator])))
            || (is_array($value) && !$is_in)
            || (is_object($value) && !$value instanceof \Stringable)
            || is_resource($value)) {
            throw new QueryException('Unable to build query: invalid value for operator (' . $operator . ') for column (' . self::describe($column) . ')');
        }

    }

    /**
     * @param string $condition (and/or)
     * @param string $column
     * @param string $operator
     * @param mixed $value
     * @return void
     * @throws QueryException
     */
    private function addCondition(string $condition, string $column, string $operator, mixed $value): void
    {

        if (!isset($this->query[self::QUERY_WHERE])) {
            $condition = ' WHERE ';
        } else if (str_ends_with($this->query[self::QUERY_WHERE], '(')) {
            $condition = '';
        } else {
            $condition = ' ' . $condition . ' ';
        }

        if (!in_array($operator, self::OPERATORS, true)) {
            throw new QueryException('Unable to build query: invalid operator (' . self::describe($operator) . ') for column (' . self::describe($column) . ')');
        }

        $error = $this->validateColumn($column);

        if ($error !== null) {
            throw new QueryException($error);
        }

        $this->validateValue($column, $operator, $value);

        $column = $this->parseConditionColumn($column);

        $placeholders = [];

        if (isset(self::LIKE_OPERATORS[$operator])) {

            [$prefix, $suffix, $case_sensitive, $negated] = self::LIKE_OPERATORS[$operator];

            $condition .= ($case_sensitive ? 'BINARY ' : '') . $column . ($negated ? ' NOT LIKE ' : ' LIKE ');

            if ($this->isExpression($value)) {
                $condition .= $value;
            } else {
                $placeholders[] = $prefix . $value . $suffix;
                $condition .= '?';
            }

        } else if ($operator === self::OPERATOR_IN || $operator === self::OPERATOR_NOT_IN) {

            $sql = $operator === self::OPERATOR_IN ? ' IN (' : ' NOT IN (';

            if ($this->isExpression($value)) {

                $condition .= $column . $sql . $value . ')';

            } else {

                if (is_array($value)) {

                    if (empty($value)) {
                        throw new QueryException('Unable to build query: no values specified for operator (' . $operator . ') for column (' . self::describe($column) . ')');
                    }

                    $in_values = array_values($value);

                } else {

                    $in_values = explode(',', (string)$value);

                }

                foreach ($in_values as $val) {
                    $placeholders[] = $val;
                }

                $condition .= $column . $sql . implode(',', array_fill(0, count($in_values), '?')) . ')';

            }

        } else if ($operator === self::OPERATOR_NULL || $operator === self::OPERATOR_NOT_NULL) {

            if ($value === true) {
                $value = self::VALUE_TRUE;
            } else if ($value === false) {
                $value = self::VALUE_FALSE;
            }

            $is_null = $operator === self::OPERATOR_NULL;

            if ($value == self::VALUE_TRUE) {
                $condition .= $column . ($is_null ? ' IS NULL' : ' IS NOT NULL');
            } else if ($value == self::VALUE_FALSE) {
                $condition .= $column . ($is_null ? ' IS NOT NULL' : ' IS NULL');
            } else {
                throw new QueryException('Unable to build query: invalid value for operator (' . $operator . ')');
            }

        } else {

            $sql = self::COMPARISON_OPERATORS[$operator];

            if ($this->isExpression($value)) {

                $condition .= $column . ' ' . $sql . ' ' . $value;

            } else if ($value == '') { // Empty string needs no placeholder

                $condition .= $column . " " . $sql . " ''";

            } else {

                $placeholders[] = $value;
                $condition .= $column . ' ' . $sql . ' ?';

            }

        }

        if (!isset($this->query[self::QUERY_WHERE])) {
            $this->query[self::QUERY_WHERE] = $condition;
        } else {
            $this->query[self::QUERY_WHERE] .= $condition;
        }

        foreach ($placeholders as $placeholder) {
            $this->placeholders[] = $placeholder;
        }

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
     * The in and !in operators accept an array of values, or multiple comma-separated values.
     *
     * The "null" and "!null" operators accept one of two values: "true" and "false" (or a boolean).
     * The VALUE_* constants can be used for this purpose.
     *
     * A Raw value (see Query::raw()) is injected into the query as-is.
     *
     * DEPRECATED: When not in strict mode, a string value consisting of a single call to a supported
     * MySQL function (such as NOW()) is injected into the query instead of being bound as a parameter.
     * Use Query::raw() instead, as this will be removed in v6. See strict().
     *
     * @param string $column
     * @param string $operator
     * @param mixed $value
     * @return self
     * @throws QueryException
     */
    public function where(string $column, string $operator, mixed $value): self
    {
        $this->addCondition(self::CONDITION_AND, $column, $operator, $value);
        return $this;
    }

    /**
     * Adds an OR/AND OR clause to the query.
     *
     * See where().
     *
     * @param string $column
     * @param string $operator
     * @param mixed $value
     * @return $this
     * @throws QueryException
     */
    public function orWhere(string $column, string $operator, mixed $value): self
    {
        $this->addCondition(self::CONDITION_OR, $column, $operator, $value);
        return $this;
    }

    /**
     * Start new clause with opening parentheses.
     *
     * The condition is ignored when the group is the first item of the WHERE clause or of another group.
     *
     * @param string $condition
     * @return $this
     * @throws QueryException
     */
    public function startGroup(string $condition): self
    {

        if ($condition !== self::CONDITION_AND && $condition !== self::CONDITION_OR) {
            throw new QueryException('Unable to build query: invalid condition (' . self::describe($condition) . ')');
        }

        if (!isset($this->query[self::QUERY_WHERE])) {
            $this->query[self::QUERY_WHERE] = ' WHERE (';
        } else if (str_ends_with($this->query[self::QUERY_WHERE], '(')) { // First item of another group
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
     * Raw expressions can be used by including a Raw instance in the array of columns
     * (see Query::raw()).
     *
     * @param array $columns
     * @return self
     */
    public function groupBy(array $columns): self
    {

        if (empty($columns)) {
            return $this;
        }

        $group = [];

        foreach ($columns as $column) {

            if (!$column instanceof Raw) {
                $this->defer($this->validateColumn((string)$column));
            }

            $group[] = (string)$column;

        }

        $this->query[self::QUERY_GROUP] = ' GROUP BY ' . implode(', ', $group);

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
     * In strict mode, aliases defined in select() can be used, and are not prefixed with the table name.
     * When not in strict mode, all columns without a table name are prefixed with it, as in previous versions.
     *
     * Raw expressions can be used by including a Raw instance in the array of columns
     * (see Query::raw()). They are injected as-is, so must include the sort direction if needed.
     *
     * @param array $columns
     * @return self
     */
    public function orderBy(array $columns): self
    {

        if (empty($columns)) {
            return $this;
        }

        $order = [];

        foreach ($columns as $column) {

            if ($column instanceof Raw) {
                $order[] = (string)$column;
                continue;
            }

            $column = (string)$column;

            if (str_starts_with($column, '-')) {

                $column = ltrim($column, '-');
                $direction = ' DESC';

            } else {

                /*
                 * The + character may have been interpreted as a space if the URL
                 * was not encoded. Therefore, spaces must be trimmed from this string.
                 */

                $column = ltrim(ltrim($column, '+'), ' ');
                $direction = ' ASC';

            }

            $this->defer($this->validateColumn($column));

            if (!$this->strict || !isset($this->aliases[$column])) { // In strict mode, aliases are not prefixed
                $column = $this->parseConditionColumn($column);
            }

            $order[] = $column . $direction;

        }

        $this->query[self::QUERY_SORT] = ' ORDER BY ' . implode(', ', $order);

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
     * Returns the FROM, JOIN, WHERE and GROUP BY clauses of the query.
     *
     * @return string
     */
    private function getFromClauses(): string
    {
        return Arr::get($this->query, self::QUERY_FROM, '')
            . implode('', Arr::get($this->query, self::QUERY_INNER_JOIN, []))
            . implode('', Arr::get($this->query, self::QUERY_LEFT_JOIN, []))
            . implode('', Arr::get($this->query, self::QUERY_RIGHT_JOIN, []))
            . Arr::get($this->query, self::QUERY_WHERE, '')
            . Arr::get($this->query, self::QUERY_GROUP, '');
    }

    /**
     * Build the query.
     *
     * @return string
     */
    protected function getQuery(): string
    {

        $columns = Arr::get($this->query, self::QUERY_COLUMNS, []);

        return 'SELECT ' . Arr::get($this->query, self::QUERY_DISTINCT, '')
            . (empty($columns) ? '*' : implode(', ', $columns))
            . $this->getFromClauses()
            . Arr::get($this->query, self::QUERY_SORT, '')
            . Arr::get($this->query, self::QUERY_LIMIT, '')
            . Arr::get($this->query, self::QUERY_OFFSET, '');

    }

    /*
     * |--------------------------------------------------------------------------
     * | Execute query
     * |--------------------------------------------------------------------------
     */

    /**
     * Returns a parameter value and its PDO type, for binding in strict mode.
     *
     * Integers and booleans are bound as integers, null as null, and all other values as strings.
     *
     * @param mixed $value
     * @return array{0: mixed, 1: int}
     */
    private static function typedValue(mixed $value): array
    {

        if (is_int($value)) {
            return [$value, PDO::PARAM_INT];
        }

        if (is_bool($value)) {
            return [(int)$value, PDO::PARAM_INT];
        }

        if ($value === null) {
            return [null, PDO::PARAM_NULL];
        }

        return [is_scalar($value) || $value instanceof Stringable ? (string)$value : $value, PDO::PARAM_STR];

    }

    /**
     * Prepare and execute a query, and record its duration.
     *
     * @param string $query
     * @return PDOStatement
     * @throws PDOException
     */
    private function execute(string $query): PDOStatement
    {

        if ($this->error !== null) { // Invalid identifier in strict mode
            throw new PDOException($this->error);
        }

        $start = hrtime(true);

        try {

            $stmt = $this->pdo->prepare($query);

            if ($this->strict) {

                foreach ($this->getParameters() as $i => $value) {
                    $stmt->bindValue($i + 1, ...self::typedValue($value));
                }

                $stmt->execute();

            } else {

                $stmt->execute($this->getParameters()); // All parameters are bound as strings

            }

            return $stmt;

        } finally {

            if ($this->on_execute !== null) {
                ($this->on_execute)((hrtime(true) - $start) / 1e9);
            }

        }

    }

    /**
     * Format the result of a query.
     *
     * @param array $result
     * @return array
     */
    private function formatResult(array $result): array
    {

        foreach ($result as $k => $v) {

            if (str_contains($k, "->>'$.")) { // JSON

                $arr = explode("->>'$.", rtrim($k, "'"), 2);
                $col = $arr[0];

                $col_exp = explode('.', $col, 2);

                if (isset($col_exp[1])) {
                    $col = $col_exp[1];
                }

                Arr::set($result, $col . '.' . $arr[1], $v);
                unset($result[$k]);

            }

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

        $stmt = $this->execute($this->getQuery());

        $result = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $stmt->closeCursor();

        if ($this->has_json) {
            foreach ($result as $k => $v) {
                $result[$k] = $this->formatResult($v);
            }
        }

        return $result;

    }

    /**
     * Get the result set from a table, one row at a time as a Generator.
     *
     * The query is executed when iteration begins.
     *
     * NOTE: To avoid buffering the entire result set in memory when using MySQL,
     * the PDO connection must be created with PDO::MYSQL_ATTR_USE_BUFFERED_QUERY set to false.
     *
     * @return Generator
     */
    public function cursor(): Generator
    {

        $stmt = $this->execute($this->getQuery());

        try {

            while (is_array($row = $stmt->fetch(PDO::FETCH_ASSOC))) {
                yield $this->has_json ? $this->formatResult($row) : $row;
            }

        } finally {

            $stmt->closeCursor();

        }

    }

    /**
     * Get a single row from a table, or false on failure.
     *
     * @return mixed
     */
    public function row(): mixed
    {

        $stmt = $this->execute($this->getQuery());

        $result = $stmt->fetch(PDO::FETCH_ASSOC);

        $stmt->closeCursor();

        if (is_array($result) && $this->has_json) {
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

        $stmt = $this->execute($this->getQuery());

        $result = $stmt->fetchColumn();

        $stmt->closeCursor();

        return $result;

    }

    /**
     * Returns the query as currently built.
     *
     * Including parameters is for debugging purposes only, and the result should never be executed.
     * Placeholders within quoted strings and identifiers (such as '12:30') are not replaced.
     *
     * @param bool $include_parameters (Insert properly quoted parameters into the query)
     * @return string
     */
    public function toSql(bool $include_parameters = false): string
    {

        if ($include_parameters) {
            return Interpolator::interpolate($this->pdo, $this->getQuery(), $this->getParameters());
        }

        return $this->getQuery();

    }

    /**
     * Returns all query parameters, in the order they appear in the query.
     *
     * @return array
     */
    public function getParameters(): array
    {
        return array_merge(
            $this->join_placeholders[self::QUERY_INNER_JOIN],
            $this->join_placeholders[self::QUERY_LEFT_JOIN],
            $this->join_placeholders[self::QUERY_RIGHT_JOIN],
            $this->placeholders
        );
    }

    /**
     * Returns last raw query.
     *
     * @return string
     * @deprecated Deprecated in favor of toSql(), as this returns the query as currently built
     */
    public function getLastQuery(): string
    {
        return $this->toSql();
    }

    /**
     * Returns last query parameters.
     *
     * @return array
     * @deprecated Deprecated in favor of getParameters()
     */
    public function getLastParameters(): array
    {
        return $this->getParameters();
    }

    public const AGGREGATE_AVG = 'AVG';
    public const AGGREGATE_AVG_DISTINCT = 'AVG_DISTINCT';
    public const AGGREGATE_COUNT = 'COUNT';
    public const AGGREGATE_COUNT_DISTINCT = 'COUNT_DISTINCT';
    public const AGGREGATE_MAX = 'MAX';
    public const AGGREGATE_MIN = 'MIN';
    public const AGGREGATE_SUM = 'SUM';
    public const AGGREGATE_SUM_DISTINCT = 'SUM_DISTINCT';

    /**
     * Return calculation of an aggregate function.
     *
     * @param string $aggregate (Any AGGREGATE_* constant)
     * @param string $column
     * @param int $decimals
     * @return float
     */
    public function aggregate(string $aggregate, string $column = '*', int $decimals = 2): float
    {

        if ($column !== '*') {
            $this->defer($this->validateColumn($column));
        }

        $this->defer($this->validate($aggregate, '/^(?:AVG|AVG_DISTINCT|COUNT|COUNT_DISTINCT|MAX|MIN|SUM|SUM_DISTINCT)$/', 'aggregate'));

        return $this->executeAggregate($aggregate, $column, $decimals);

    }

    /**
     * Execute an aggregate function, without validating it.
     *
     * @param string $aggregate
     * @param string $column
     * @param int $decimals
     * @return float
     */
    private function executeAggregate(string $aggregate, string $column, int $decimals): float
    {

        $exp = explode('_', $aggregate, 2);

        if (isset($exp[1])) {
            $select = $exp[0] . '(' . $exp[1] . ' ' . $column . ')';
        } else {
            $select = $exp[0] . '(' . $column . ')';
        }

        $query = 'SELECT ' . $select
            . $this->getFromClauses()
            . Arr::get($this->query, self::QUERY_SORT, '');

        $stmt = $this->execute($query);

        $result = $stmt->fetchColumn();

        $stmt->closeCursor();

        return round((float)$result, $decimals);

    }

    /**
     * Returns total number of rows found for the query without limit restrictions.
     *
     * NOTE: To get the number of rows affected by a DELETE, use the Bayfront\SimplePdo\Db->rowCount() method.
     *
     * @return int
     * @deprecated Depreciated in favor of aggregate()
     */
    public function getTotalRows(): int
    {
        return (int)$this->executeAggregate(self::AGGREGATE_COUNT, '*', 2);
    }

}
