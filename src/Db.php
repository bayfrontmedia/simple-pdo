<?php

declare(strict_types=1);

namespace Bayfront\SimplePdo;

use Bayfront\SimplePdo\Exceptions\InvalidDatabaseException;
use Bayfront\SimplePdo\Exceptions\QueryException;
use PDO;
use PDOStatement;

class Db
{

    private array $db_connections = []; // Db connections as PDO objects
    private string $current_db_name;

    public const string DB_DEFAULT = 'default';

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
     * @param string $db_name (Name must be unique)
     * @param bool $make_current (Use this connection for all subsequent queries)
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

        if (true === $make_current) {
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
     * @param string $db_name (Leaving this parameter blank will return the PDO instance of the current database)
     * @return PDO
     * @throws InvalidDatabaseException
     */
    public function getConnection(string $db_name = ''): PDO
    {

        if ($db_name == '') {
            $db_name = $this->current_db_name;
        }

        if (isset($this->db_connections[$db_name])) {
            return $this->db_connections[$db_name];
        }

        throw new InvalidDatabaseException('Database is not defined');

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
     * @return array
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

    private ?PDOStatement $stmt = NULL; // PDOStatement object
    private string $last_query = ''; // Last prepared query
    private array $parameters = [];
    private array $query_stats = []; // Number of queries and total duration for each database

    /**
     * Prepare and execute a query, optionally fetching its result,
     * and record the query duration even if it fails.
     *
     * @param string $query
     * @param array $params
     * @param callable|null $fetch (Receives the executed PDOStatement and returns the result)
     * @return mixed
     */
    private function run(string $query, array $params = [], ?callable $fetch = NULL): mixed
    {

        $start = hrtime(true);

        $this->stmt = NULL;
        $this->last_query = $query;
        $this->parameters = $params;

        try {

            $this->stmt = $this->prepare($query);

            $this->bindParams($params);

            $executed = $this->stmt->execute();

            if (NULL === $fetch) {
                return $executed;
            }

            return $fetch($this->stmt);

        } finally {

            $this->setQueryTime($this->current_db_name, (hrtime(true) - $start) / 1e9); // Record query duration

        }

    }

    /**
     * Prepares a statement for execution and returns a statement object.
     *
     * @param string $query
     * @return PDOStatement
     */
    private function prepare(string $query): PDOStatement
    {
        return $this->getCurrentConnection()->prepare($query); // PDOStatement object
    }

    /**
     * Binds multiple values to parameters from placeholders,
     * and sets the most applicable data type for the parameter.
     *
     * @param array $params
     * @return void
     */
    private function bindParams(array $params): void
    {

        foreach ($params as $placeholder => $value) {

            if (is_int($placeholder)) {
                $placeholder = $placeholder + 1;
            } else {
                $placeholder = ':' . $placeholder;
            }

            $type = match (true) {
                is_bool($value) => PDO::PARAM_BOOL,
                is_null($value) => PDO::PARAM_NULL,
                is_int($value) => PDO::PARAM_INT,
                default => PDO::PARAM_STR,
            };

            $this->stmt->bindValue($placeholder, $value, $type);

        }

    }

    /**
     * Builds a WHERE clause from key = value conditions.
     *
     * @param array $conditions
     * @return array (WHERE clause and its parameters)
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
     * Execute a query.
     *
     * @param string $query
     * @param array $params
     * @return bool
     */
    public function query(string $query, array $params = []): bool
    {
        return $this->run($query, $params);
    }

    /**
     * Returns the result set from a table.
     *
     * @param string $query
     * @param array $params
     * @param bool $return_array (When false, the result set will be returned as an object)
     * @return mixed
     */
    public function select(string $query, array $params = [], bool $return_array = true): mixed
    {

        $mode = $return_array ? PDO::FETCH_ASSOC : PDO::FETCH_OBJ;

        return $this->run($query, $params, fn(PDOStatement $stmt) => $stmt->fetchAll($mode));

    }

    /**
     * Returns a single row from a table, or false if not existing.
     *
     * @param string $query
     * @param array $params
     * @param bool $return_array (When false, the result set will be returned as an object)
     * @return mixed
     */
    public function row(string $query, array $params = [], bool $return_array = true): mixed
    {

        $mode = $return_array ? PDO::FETCH_ASSOC : PDO::FETCH_OBJ;

        return $this->run($query, $params, fn(PDOStatement $stmt) => $stmt->fetch($mode));

    }

    /**
     * Returns a single column from a single row of a table, or false if not existing.
     *
     * @param string $query
     * @param array $params
     * @return mixed
     */
    public function single(string $query, array $params = []): mixed
    {
        return $this->run($query, $params, fn(PDOStatement $stmt) => $stmt->fetchColumn());
    }

    /**
     * Inserts a new row.
     *
     * Table and column names must be valid identifiers.
     *
     * @param string $table
     * @param array $values
     * @param bool $overwrite (Overwrite preexisting values if they exist)
     * @return bool
     * @throws QueryException
     */
    public function insert(string $table, array $values, bool $overwrite = true): bool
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

        if (true === $overwrite) {

            $updates = [];

            foreach ($columns as $column) {
                $updates[] = $column . ' = VALUES(' . $column . ')';
            }

            $query .= ' ON DUPLICATE KEY UPDATE ' . implode(', ', $updates);

        }

        return $this->run($query, array_values($values));

    }

    /**
     * Updates an existing row.
     *
     * Table and column names must be valid identifiers.
     *
     * @param string $table
     * @param array $values
     * @param array $conditions (Where key = value)
     * @return bool
     * @throws QueryException
     */
    public function update(string $table, array $values, array $conditions): bool
    {

        if (empty($values)) {
            throw new QueryException('Unable to build query: no values specified');
        }

        $set = [];

        foreach (array_keys($values) as $column) {
            $set[] = Identifier::quote((string)$column) . ' = ?';
        }

        [$where, $where_params] = $this->buildWhere($conditions);

        $query = 'UPDATE ' . Identifier::quote($table) . ' SET ' . implode(', ', $set) . $where;

        // Return bool if rows were actually updated

        return $this->run($query, array_merge(array_values($values), $where_params), fn(PDOStatement $stmt) => $stmt->rowCount() > 0);

    }

    /**
     * Deletes row(s).
     *
     * NOTE: Leaving the $conditions array empty will delete all rows of the table, so use with caution!
     *
     * For this reason, the $conditions array must be passed to this method as an added precaution.
     *
     * Table and column names must be valid identifiers.
     *
     * @param string $table
     * @param array $conditions (Where key = value)
     * @return bool
     * @throws QueryException
     */
    public function delete(string $table, array $conditions): bool
    {

        [$where, $params] = $this->buildWhere($conditions);

        /** @noinspection SqlWithoutWhere */

        $query = 'DELETE FROM ' . Identifier::quote($table) . $where;

        // Return bool if rows were actually deleted

        return $this->run($query, $params, fn(PDOStatement $stmt) => $stmt->rowCount() > 0);

    }

    /**
     * Returns number of rows in a table that matches given conditions.
     *
     * @param string $table
     * @param array $conditions (Where key = value)
     * @return int
     * @throws QueryException
     */
    public function count(string $table, array $conditions = []): int
    {

        [$where, $params] = $this->buildWhere($conditions);

        $query = 'SELECT COUNT(*) FROM ' . Identifier::quote($table) . $where;

        return (int)$this->run($query, $params, fn(PDOStatement $stmt) => $stmt->fetchColumn());

    }

    /**
     * Checks if rows exist in a table that matches given conditions.
     *
     * @param string $table
     * @param array $conditions (Where key = value)
     * @return bool
     * @throws QueryException
     */
    public function exists(string $table, array $conditions = []): bool
    {

        [$where, $params] = $this->buildWhere($conditions);

        $query = 'SELECT 1 FROM ' . Identifier::quote($table) . $where . ' LIMIT 1';

        return $this->run($query, $params, fn(PDOStatement $stmt) => $stmt->fetchColumn() !== false);

    }

    /**
     * Returns sum of column in a table that matches given conditions.
     *
     * @param string $table
     * @param string $column
     * @param array $conditions (Where key = value)
     * @return int
     * @throws QueryException
     */
    public function sum(string $table, string $column, array $conditions = []): int
    {

        [$where, $params] = $this->buildWhere($conditions);

        $query = 'SELECT SUM(' . Identifier::quote($column) . ') FROM ' . Identifier::quote($table) . $where;

        return (int)$this->run($query, $params, fn(PDOStatement $stmt) => $stmt->fetchColumn());

    }

    /**
     * Begins a transaction.
     *
     * Once a transaction has begun, all database modifications across multiple queries
     * will be rolled back if any fail, or if cancelled by calling cancelTransaction().
     *
     * @return bool
     */
    public function beginTransaction(): bool
    {
        return $this->getCurrentConnection()->beginTransaction();
    }

    /**
     * Commits a transaction.
     *
     * @return bool
     */
    public function commitTransaction(): bool
    {
        return $this->getCurrentConnection()->commit();
    }

    /**
     * Cancels a transaction which has begun, and rolls back any modifications
     * since the transaction began.
     *
     * @return bool
     */
    public function rollbackTransaction(): bool
    {
        return $this->getCurrentConnection()->rollback();
    }

    /*
     * |--------------------------------------------------------------------------
     * | Query information
     * |--------------------------------------------------------------------------
     */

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
            return Interpolator::interpolate($this->getCurrentConnection(), $this->last_query, $this->parameters);
        }

        return $this->last_query;
    }

    /**
     * Returns last query parameters.
     *
     * @return array
     */
    public function getLastParameters(): array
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

        if (NULL === $this->stmt) {
            return 0;
        }

        return $this->stmt->rowCount();

    }

    /**
     * Returns the ID of the last inserted row.
     *
     * @return string
     */
    public function lastInsertId(): string
    {
        return $this->getCurrentConnection()->lastInsertId();
    }

    /**
     * Add query time to be tracked using getQueryTime and getTotalQueries.
     * This is helpful to track queries using the query builder.
     *
     * @param string $db_name
     * @param float $duration (Seconds as float)
     * @return void
     */
    public function setQueryTime(string $db_name, float $duration = 0): void
    {
        $this->query_stats[$db_name]['count'] = ($this->query_stats[$db_name]['count'] ?? 0) + 1;
        $this->query_stats[$db_name]['time'] = ($this->query_stats[$db_name]['time'] ?? 0.0) + $duration;
    }

    /**
     * Returns the total time elapsed in seconds for all queries executed for a given database.
     *
     * @param int $decimals (Number of decimal points to return)
     * @param string $db_name (Leaving this parameter blank will return the time elapsed for all database connections)
     * @return float
     */
    public function getQueryTime(int $decimals = 3, string $db_name = ''): float
    {

        if ($db_name == '') {
            return round(array_sum(array_column($this->query_stats, 'time')), $decimals);
        }

        return round($this->query_stats[$db_name]['time'] ?? 0.0, $decimals);

    }

    /**
     * Returns the total number of queries executed for a given database.
     *
     * @param string $db_name (Leaving this parameter blank will return the total queries for all database connections)
     * @return int
     */
    public function getTotalQueries(string $db_name = ''): int
    {

        if ($db_name == '') {
            return (int)array_sum(array_column($this->query_stats, 'count'));
        }

        return $this->query_stats[$db_name]['count'] ?? 0;

    }

}
