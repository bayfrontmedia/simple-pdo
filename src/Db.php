<?php

declare(strict_types=1);

namespace Bayfront\SimplePdo;

use Bayfront\SimplePdo\Exceptions\InvalidDatabaseException;
use Bayfront\SimplePdo\Exceptions\QueryException;
use Bayfront\SimplePdo\Exceptions\TransactionException;
use Closure;
use PDO;
use PDOException;
use PDOStatement;
use Throwable;

class Db
{

    public const string DB_DEFAULT = 'default';

    /**
     * Used in place of conditions to update or delete all rows of a table.
     */
    public const string ALL_ROWS = '*';

    /** @var array<string, PDO> Db connections as PDO objects */
    private array $db_connections = [];

    private string $current_db_name;

    /**
     * Constructor.
     *
     * Sets given PDO instance as current database connection.
     *
     * @param PDO $pdo
     * @param string $db_name
     */
    public function __construct(PDO $pdo, string $db_name = self::DB_DEFAULT)
    {
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION); // Throw exceptions
        $this->db_connections[$db_name] = $pdo;
        $this->current_db_name = $db_name;
        $this->last_db_name = $db_name;
    }

    /*
     * |--------------------------------------------------------------------------
     * | Database connections
     * |--------------------------------------------------------------------------
     */

    /**
     * Add a PDO instance.
     *
     * @param PDO $pdo
     * @param string $db_name Name must be unique
     * @param bool $make_current Use this connection for all subsequent queries
     * @return self
     * @throws InvalidDatabaseException
     */
    public function addConnection(PDO $pdo, string $db_name, bool $make_current = false): self
    {

        if (isset($this->db_connections[$db_name])) {
            throw new InvalidDatabaseException('Database name already used');
        }

        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION); // Throw exceptions

        $this->db_connections[$db_name] = $pdo;

        if ($make_current) {
            $this->current_db_name = $db_name;
        }

        return $this;

    }

    /**
     * Use a given database connection for all subsequent queries.
     *
     * @param string $db_name
     * @return self
     * @throws InvalidDatabaseException
     */
    public function useConnection(string $db_name): self
    {

        if (!isset($this->db_connections[$db_name])) {
            throw new InvalidDatabaseException('Database is not defined');
        }

        $this->current_db_name = $db_name;

        return $this;

    }

    /**
     * Returns the raw PDO instance of a given database.
     *
     * @param string $db_name Leaving this parameter blank will return the PDO instance of the current database
     * @return PDO
     * @throws InvalidDatabaseException
     */
    public function getConnection(string $db_name = ''): PDO
    {

        if ($db_name === '') {
            $db_name = $this->current_db_name;
        }

        return $this->db_connections[$db_name] ?? throw new InvalidDatabaseException('Database is not defined');

    }

    /**
     * Returns the raw PDO instance of the current database.
     *
     * @return PDO
     */
    public function getCurrentConnection(): PDO
    {
        return $this->db_connections[$this->current_db_name];
    }

    /**
     * Returns name of the current database connection.
     *
     * @return string
     */
    public function getCurrentConnectionName(): string
    {
        return $this->current_db_name;
    }

    /**
     * Returns array of all database connection names.
     *
     * @return list<string>
     */
    public function getConnectionNames(): array
    {
        return array_keys($this->db_connections);
    }

    /**
     * Checks if a database connection exists with a given name.
     *
     * @param string $db_name
     * @return bool
     */
    public function connectionExists(string $db_name): bool
    {
        return isset($this->db_connections[$db_name]);
    }

    /*
     * |--------------------------------------------------------------------------
     * | Queries
     * |--------------------------------------------------------------------------
     */

    private string $last_query = ''; // Last prepared query
    private string $last_db_name; // Connection used by the last query

    /** @var array<mixed> */
    private array $parameters = [];

    private int $row_count = 0; // Rows affected by the last query

    /** @var array<string, array{count: int, time: float}> Number of queries and total duration for each database */
    private array $query_stats = [];

    private ?string $transaction_db_name = null; // Connection used by the current transaction

    /**
     * Returns a closure which records the duration of a query for a given database.
     *
     * @param string $db_name
     * @return Closure(float): void
     */
    private function recorder(string $db_name): Closure
    {
        return function (float $duration) use ($db_name): void {
            $this->query_stats[$db_name]['count'] = ($this->query_stats[$db_name]['count'] ?? 0) + 1;
            $this->query_stats[$db_name]['time'] = ($this->query_stats[$db_name]['time'] ?? 0.0) + $duration;
        };
    }

    /**
     * Prepare and execute a query on the current connection, optionally fetching its result,
     * and record the query duration even if it fails.
     *
     * The statement is released once the result has been fetched.
     *
     * @param string $query
     * @param array<mixed> $params
     * @param (Closure(PDOStatement): mixed)|null $fetch Receives the executed statement and returns the result
     * @return mixed
     * @throws QueryException
     */
    private function run(string $query, array $params = [], ?Closure $fetch = null): mixed
    {

        $this->last_query = $query;
        $this->last_db_name = $this->current_db_name;
        $this->parameters = $params;
        $this->row_count = 0;

        $stmt = Executor::execute($this->getCurrentConnection(), $query, $params, $this->recorder($this->current_db_name));

        try {

            $result = $fetch === null ? true : $fetch($stmt);

            $this->row_count = $stmt->rowCount();

        } catch (PDOException $e) {

            // The message is not exposed, as it may contain parts of the query or its values
            throw new QueryException('Unable to execute query (SQLSTATE ' . $e->getCode() . ')', 0, $e);

        } finally {

            $stmt->closeCursor();

        }

        return $result;

    }

    /**
     * Convert a numeric value returned by the database to a number.
     *
     * @param mixed $value
     * @return int|float
     */
    private static function toNumber(mixed $value): int|float
    {

        return match (true) {
            is_int($value), is_float($value) => $value,
            is_numeric($value) => $value + 0,
            default => 0
        };

    }

    /**
     * Builds a WHERE clause from key = value conditions.
     *
     * @param array<mixed> $conditions
     * @return array{string, list<mixed>} WHERE clause and its parameters
     * @throws QueryException
     */
    private function buildWhere(array $conditions): array
    {

        if (empty($conditions)) {
            return ['', []];
        }

        $clauses = [];
        $params = [];

        foreach ($conditions as $k => $v) {

            $column = Identifier::quote((string)$k);

            if ($v === null) {

                $clauses[] = $column . ' IS NULL';

            } else {

                $clauses[] = $column . ' = ?';
                $params[] = $v;

            }

        }

        return [' WHERE ' . implode(' AND ', $clauses), $params];

    }

    /**
     * Builds a WHERE clause for queries which modify rows.
     *
     * To prevent modifying all rows by mistake, conditions are required unless Db::ALL_ROWS is given.
     *
     * @param array<mixed>|string $conditions
     * @return array{string, list<mixed>} WHERE clause and its parameters
     * @throws QueryException
     */
    private function buildRequiredWhere(array|string $conditions): array
    {

        if ($conditions === self::ALL_ROWS) {
            return ['', []];
        }

        if (!is_array($conditions) || empty($conditions)) {
            throw new QueryException('Unable to build query: no conditions specified (use Db::ALL_ROWS to affect all rows)');
        }

        return $this->buildWhere($conditions);

    }

    /**
     * Execute a query.
     *
     * Returns the number of rows affected by the query.
     * When using the MySql adapter, rows matched by an UPDATE are included even if their values did not change.
     *
     * @param string $query
     * @param array<mixed> $params
     * @return int
     * @throws QueryException
     */
    public function query(string $query, array $params = []): int
    {
        $this->run($query, $params);
        return $this->row_count;
    }

    /**
     * Returns the result set from a table.
     *
     * @param string $query
     * @param array<mixed> $params
     * @param bool $return_array When false, each row will be returned as an object
     * @return array<mixed>
     * @throws QueryException
     */
    public function select(string $query, array $params = [], bool $return_array = true): array
    {

        $mode = $return_array ? PDO::FETCH_ASSOC : PDO::FETCH_OBJ;

        /** @var array<mixed> */
        return $this->run($query, $params, fn(PDOStatement $stmt): array => $stmt->fetchAll($mode));

    }

    /**
     * Returns a single row from a table, or false if not existing.
     *
     * @param string $query
     * @param array<mixed> $params
     * @param bool $return_array When false, the row will be returned as an object
     * @return mixed
     * @throws QueryException
     */
    public function row(string $query, array $params = [], bool $return_array = true): mixed
    {

        $mode = $return_array ? PDO::FETCH_ASSOC : PDO::FETCH_OBJ;

        return $this->run($query, $params, fn(PDOStatement $stmt): mixed => $stmt->fetch($mode));

    }

    /**
     * Returns a single column from a single row of a table, or false if not existing.
     *
     * @param string $query
     * @param array<mixed> $params
     * @return mixed
     * @throws QueryException
     */
    public function single(string $query, array $params = []): mixed
    {
        return $this->run($query, $params, fn(PDOStatement $stmt): mixed => $stmt->fetchColumn());
    }

    /**
     * Returns a query builder for a table, using the current connection.
     *
     * The duration of each query it executes is recorded, and available using getQueryTime() and getTotalQueries().
     *
     * @param string $table An alias can be used with the format of "table alias" or "table AS alias"
     * @return Query
     * @throws QueryException
     */
    public function table(string $table): Query
    {
        return new Query($this->getCurrentConnection(), $this->recorder($this->current_db_name))->table($table);
    }

    /**
     * Inserts a new row.
     *
     * When $overwrite is true, the values of an existing row with the same primary or unique key are updated instead.
     *
     * Returns the number of affected rows, as reported by MySQL:
     * 1 when a row is inserted, and when $overwrite is true,
     * 2 when an existing row is updated (or 1 when its values did not change, when using the MySql adapter).
     *
     * Table and column names must be valid identifiers.
     *
     * @param string $table
     * @param array<mixed> $values Column => value
     * @param bool $overwrite Overwrite preexisting values if they exist
     * @return int
     * @throws QueryException
     */
    public function insert(string $table, array $values, bool $overwrite = false): int
    {

        if (empty($values)) {
            throw new QueryException('Unable to build query: no values specified');
        }

        $columns = [];

        foreach (array_keys($values) as $column) {
            $columns[] = Identifier::quote((string)$column);
        }

        $query = 'INSERT INTO ' . Identifier::quote($table)
            . ' (' . implode(', ', $columns) . ') VALUES ('
            . implode(', ', array_fill(0, count($values), '?')) . ')';

        if ($overwrite) {

            $updates = [];

            foreach ($columns as $column) {
                $updates[] = $column . ' = `new_row`.' . $column;
            }

            $query .= ' AS `new_row` ON DUPLICATE KEY UPDATE ' . implode(', ', $updates);

        }

        return $this->query($query, array_values($values));

    }

    /**
     * Updates existing row(s).
     *
     * Returns true if any rows matched the conditions.
     * When using the MySql adapter, this includes rows which already had the given values.
     *
     * To prevent updating all rows by mistake, conditions are required.
     * To update all rows of the table, use Db::ALL_ROWS in place of the conditions.
     *
     * Table and column names must be valid identifiers.
     *
     * @param string $table
     * @param array<mixed> $values Column => value
     * @param array<mixed>|string $conditions Where key = value, or Db::ALL_ROWS to update all rows
     * @return bool
     * @throws QueryException
     */
    public function update(string $table, array $values, array|string $conditions): bool
    {

        if (empty($values)) {
            throw new QueryException('Unable to build query: no values specified');
        }

        $set = [];

        foreach (array_keys($values) as $column) {
            $set[] = Identifier::quote((string)$column) . ' = ?';
        }

        [$where, $where_params] = $this->buildRequiredWhere($conditions);

        $query = 'UPDATE ' . Identifier::quote($table) . ' SET ' . implode(', ', $set) . $where;

        $this->run($query, [...array_values($values), ...$where_params]);

        return $this->row_count > 0;

    }

    /**
     * Deletes row(s).
     *
     * Returns true if any rows were deleted.
     *
     * To prevent deleting all rows by mistake, conditions are required.
     * To delete all rows of the table, use Db::ALL_ROWS in place of the conditions.
     *
     * Table and column names must be valid identifiers.
     *
     * @param string $table
     * @param array<mixed>|string $conditions Where key = value, or Db::ALL_ROWS to delete all rows
     * @return bool
     * @throws QueryException
     */
    public function delete(string $table, array|string $conditions): bool
    {

        [$where, $params] = $this->buildRequiredWhere($conditions);

        /** @noinspection SqlWithoutWhere */

        $query = 'DELETE FROM ' . Identifier::quote($table) . $where;

        $this->run($query, $params);

        return $this->row_count > 0;

    }

    /**
     * Returns number of rows in a table that matches given conditions.
     *
     * @param string $table
     * @param array<mixed> $conditions Where key = value
     * @return int
     * @throws QueryException
     */
    public function count(string $table, array $conditions = []): int
    {

        [$where, $params] = $this->buildWhere($conditions);

        $query = 'SELECT COUNT(*) FROM ' . Identifier::quote($table) . $where;

        return (int)self::toNumber($this->single($query, $params));

    }

    /**
     * Checks if rows exist in a table that matches given conditions.
     *
     * @param string $table
     * @param array<mixed> $conditions Where key = value
     * @return bool
     * @throws QueryException
     */
    public function exists(string $table, array $conditions = []): bool
    {

        [$where, $params] = $this->buildWhere($conditions);

        $query = 'SELECT 1 FROM ' . Identifier::quote($table) . $where . ' LIMIT 1';

        return $this->single($query, $params) !== false;

    }

    /**
     * Returns sum of column in a table that matches given conditions.
     *
     * Returns a float if the sum has a fractional part, and 0 if there are no matching rows.
     *
     * @param string $table
     * @param string $column
     * @param array<mixed> $conditions Where key = value
     * @return int|float
     * @throws QueryException
     */
    public function sum(string $table, string $column, array $conditions = []): int|float
    {

        [$where, $params] = $this->buildWhere($conditions);

        $query = 'SELECT SUM(' . Identifier::quote($column) . ') FROM ' . Identifier::quote($table) . $where;

        return self::toNumber($this->single($query, $params));

    }

    /*
     * |--------------------------------------------------------------------------
     * | Transactions
     * |--------------------------------------------------------------------------
     */

    /**
     * Returns the connection used by the current transaction, or the current connection.
     *
     * @return PDO
     */
    private function getTransactionConnection(): PDO
    {
        return $this->db_connections[$this->transaction_db_name ?? $this->current_db_name];
    }

    /**
     * Execute a callback within a transaction.
     *
     * The transaction is committed when the callback returns, or rolled back if it throws (and the exception is rethrown).
     * The transaction uses the current connection, which is restored once the callback finishes.
     *
     * @template T
     * @param callable(self): T $callback Receives the Db instance
     * @return T The value returned by the callback
     * @throws TransactionException
     * @throws Throwable Anything thrown by the callback, after the transaction is rolled back
     */
    public function transaction(callable $callback): mixed
    {

        $db_name = $this->current_db_name;

        $this->beginTransaction();

        try {

            $result = $callback($this);

            $this->commitTransaction();

            return $result;

        } catch (Throwable $e) {

            if ($this->inTransaction()) {
                $this->rollbackTransaction();
            }

            throw $e;

        } finally {

            $this->current_db_name = $db_name;

        }

    }

    /**
     * Begins a transaction on the current connection.
     *
     * Once a transaction has begun, all database modifications across multiple queries
     * will be rolled back if cancelled by calling rollbackTransaction().
     *
     * The transaction is committed or rolled back on the same connection,
     * even if a different connection is used in the meantime.
     * Using transaction() is recommended, as it commits or rolls back automatically.
     *
     * @return bool
     * @throws TransactionException
     */
    public function beginTransaction(): bool
    {

        if ($this->inTransaction()) {
            throw new TransactionException('Unable to begin transaction: a transaction has already begun');
        }

        try {
            $result = $this->getCurrentConnection()->beginTransaction();
        } catch (PDOException $e) {
            throw new TransactionException('Unable to begin transaction', 0, $e);
        }

        $this->transaction_db_name = $this->current_db_name;

        return $result;

    }

    /**
     * Commits a transaction.
     *
     * @return bool
     * @throws TransactionException
     */
    public function commitTransaction(): bool
    {

        try {
            return $this->getTransactionConnection()->commit();
        } catch (PDOException $e) {
            throw new TransactionException('Unable to commit transaction', 0, $e);
        } finally {
            $this->transaction_db_name = null;
        }

    }

    /**
     * Cancels a transaction which has begun, and rolls back any modifications
     * since the transaction began.
     *
     * @return bool
     * @throws TransactionException
     */
    public function rollbackTransaction(): bool
    {

        try {
            return $this->getTransactionConnection()->rollBack();
        } catch (PDOException $e) {
            throw new TransactionException('Unable to roll back transaction', 0, $e);
        } finally {
            $this->transaction_db_name = null;
        }

    }

    /**
     * Checks if a transaction is active.
     *
     * @return bool
     */
    public function inTransaction(): bool
    {
        return $this->getTransactionConnection()->inTransaction();
    }

    /*
     * |--------------------------------------------------------------------------
     * | Query information
     * |--------------------------------------------------------------------------
     */

    /**
     * Returns the last query executed by this instance, optionally with its parameters inserted.
     *
     * Queries executed by query builders created with table() are not included; use their own toSql() method.
     *
     * Including parameters is for debugging purposes only, and the result should never be executed.
     * Placeholders within quoted strings and identifiers (such as '12:30') are not replaced.
     *
     * @param bool $include_parameters Insert parameters into the query
     * @return string
     */
    public function toSql(bool $include_parameters = false): string
    {

        if ($include_parameters) {
            return Interpolator::interpolate($this->db_connections[$this->last_db_name], $this->last_query, $this->parameters);
        }

        return $this->last_query;

    }

    /**
     * Returns the parameters of the last query executed by this instance.
     *
     * @return array<mixed>
     */
    public function getParameters(): array
    {
        return $this->parameters;
    }

    /**
     * Returns the number of rows affected by the last statement.
     *
     * @return int
     */
    public function rowCount(): int
    {
        return $this->row_count;
    }

    /**
     * Returns the ID of the last inserted row, using the connection the last query was executed on.
     *
     * @return string
     */
    public function lastInsertId(): string
    {
        return (string)$this->db_connections[$this->last_db_name]->lastInsertId();
    }

    /**
     * Returns the total time elapsed in seconds for all queries executed for a given database,
     * including queries executed by query builders created with table().
     *
     * @param int $decimals Number of decimal points to return
     * @param string $db_name Leaving this parameter blank will return the time elapsed for all database connections
     * @return float
     */
    public function getQueryTime(int $decimals = 3, string $db_name = ''): float
    {

        if ($db_name === '') {
            return round(array_sum(array_column($this->query_stats, 'time')), $decimals);
        }

        return round($this->query_stats[$db_name]['time'] ?? 0.0, $decimals);

    }

    /**
     * Returns the total number of queries executed for a given database,
     * including queries executed by query builders created with table().
     *
     * @param string $db_name Leaving this parameter blank will return the total queries for all database connections
     * @return int
     */
    public function getTotalQueries(string $db_name = ''): int
    {

        if ($db_name === '') {
            return (int)array_sum(array_column($this->query_stats, 'count'));
        }

        return $this->query_stats[$db_name]['count'] ?? 0;

    }

}
