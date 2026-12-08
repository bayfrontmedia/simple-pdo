<?php

namespace Bayfront\SimplePdo;

use Bayfront\SimplePdo\Exceptions\InvalidDatabaseException;
use PDO;
use PDOStatement;
use Throwable;

class Db
{

    private static array $db_connections = []; // Db connections as PDO objects
    private static int $instances = 0; // Number of existing instances which share the connections
    private string $current_db_name;

    public const DB_DEFAULT = 'default';

    /**
     * Can be used as the $conditions of delete() to explicitly delete all rows of a table.
     * This is forward compatible with Simple PDO v6, which requires it.
     */
    public const ALL_ROWS = [];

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
        self::$db_connections[$db_name] = $pdo;
        $this->current_db_name = $db_name;
        self::$instances++;
    }

    public function __clone()
    {
        self::$instances++;
    }

    /**
     * Database connections are shared by all instances,
     * so they are only disconnected once no instances remain.
     */
    public function __destruct()
    {

        self::$instances--;

        if (self::$instances <= 0) {
            self::$instances = 0;
            $this->disconnectAll();
        }

    }

    /**
     * Disconnects from all databases.
     *
     * @return void
     */
    private function disconnectAll(): void
    {
        foreach (self::$db_connections as $k => $connection) {
            self::$db_connections[$k] = NULL;
            unset(self::$db_connections[$k]);
        }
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

        if (isset(self::$db_connections[$db_name])) {
            throw new InvalidDatabaseException('Database name already used');
        }

        self::$db_connections[$db_name] = $pdo;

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

        if (!isset(self::$db_connections[$db_name])) {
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

        if (isset(self::$db_connections[$db_name])) {
            return self::$db_connections[$db_name];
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
        return self::$db_connections[$this->current_db_name];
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
        return array_keys(self::$db_connections);
    }

    /**
     * Checks if a database connection exists with a given name.
     *
     * @param string $db_name
     * @return bool
     */
    public function connectionExists(string $db_name): bool
    {
        return isset(self::$db_connections[$db_name]);
    }

    /*
     * |--------------------------------------------------------------------------
     * | Queries
     * |--------------------------------------------------------------------------
     */

    private mixed $query_start; // Microtime for query start
    private mixed $stmt = NULL; // PDOStatement object
    private string $raw_query = ''; // Last raw query (legacy format, see getLastQuery)
    private string $sql = ''; // Last query, with placeholders
    private array $parameters = [];
    private string $last_db_name = ''; // Connection the last query was executed on
    private array $query_counts = []; // Number of queries executed, by connection name
    private array $query_times = []; // Total duration in seconds of queries executed, by connection name

    /**
     * Resets all query-specific data and begins timer for current query.
     *
     * @return void
     */
    private function reset(): void
    {
        $this->query_start = microtime(true);
        $this->stmt = NULL;
        $this->raw_query = '';
        $this->sql = '';
        $this->parameters = [];
        $this->last_db_name = $this->current_db_name;
    }

    /**
     * Record the duration of the current query.
     *
     * @return void
     */
    private function recordDuration(): void
    {
        $this->addQueryTime($this->last_db_name, microtime(true) - $this->query_start);
    }

    /**
     * Add a query to the count and total duration of a connection.
     *
     * Only the count and total are kept, so memory usage does not grow with the number of queries.
     *
     * @param string $db_name
     * @param float $duration
     * @return void
     */
    private function addQueryTime(string $db_name, float $duration): void
    {
        $this->query_counts[$db_name] = ($this->query_counts[$db_name] ?? 0) + 1;
        $this->query_times[$db_name] = ($this->query_times[$db_name] ?? 0) + $duration;
    }

    /**
     * Prepare and execute a query built by this class, using positional parameters.
     *
     * @param string $query
     * @param string $raw_query
     * @param array $params
     * @return bool
     */
    private function executeBuiltQuery(string $query, string $raw_query, array $params): bool
    {

        $this->sql = $query;
        $this->raw_query = $raw_query;
        $this->parameters = array_values($params);

        $this->stmt = $this->prepare($query);

        return $this->stmt->execute($this->parameters);

    }

    /**
     * Begin, prepare and execute query.
     *
     * @param string $query
     * @param array $params
     * @return bool
     */
    private function executeQuery(string $query, array $params = []): bool
    {
        $this->reset();

        $this->stmt = $this->prepare($query);

        $this->sql = $query;

        $this->raw_query = $query;

        $this->bindParams($params);

        return $this->stmt->execute();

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
     * Named parameters can be given with or without a leading ":".
     *
     * @param array $params
     * @return void
     */
    private function bindParams(array $params): void
    {

        $this->parameters = $params;

        $offset = 0; // Position in the raw query after the last replaced positional placeholder

        foreach ($params as $placeholder => $value) {

            if (is_int($placeholder)) {
                $placeholder = $placeholder + 1;
            } else {
                $placeholder = ':' . ltrim($placeholder, ':');
            }

            $type = match (true) {
                is_bool($value) => PDO::PARAM_BOOL,
                is_null($value) => PDO::PARAM_NULL,
                is_int($value) => PDO::PARAM_INT,
                default => PDO::PARAM_STR,
            };

            $this->stmt->bindValue($placeholder, $value, $type);

            // Legacy raw query

            $replacement = is_scalar($value) ? (string)$value : '';

            if (is_int($placeholder)) {

                $position = strpos($this->raw_query, '?', $offset);

                if ($position !== false) {
                    $this->raw_query = substr_replace($this->raw_query, $replacement, $position, 1);
                    $offset = $position + strlen($replacement);
                }

            } else {
                $this->raw_query = str_replace($placeholder, $replacement, $this->raw_query);
            }

        }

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

        $return = $this->executeQuery($query, $params);

        $this->recordDuration();

        return $return;

    }

    /**
     * Returns the result set from a table, or false on failure.
     *
     * @param string $query
     * @param array $params
     * @param bool $return_array (When false, the result set will be returned as an object)
     * @return mixed
     */
    public function select(string $query, array $params = [], bool $return_array = true): mixed
    {

        $this->executeQuery($query, $params);

        if ($return_array) {
            $return = $this->stmt->fetchAll(PDO::FETCH_ASSOC);
        } else {
            $return = $this->stmt->fetchAll(PDO::FETCH_OBJ);
        }

        $this->recordDuration();

        return $return;

    }

    /**
     * Returns a single row from a table, or false on failure.
     *
     * @param string $query
     * @param array $params
     * @param bool $return_array (When false, the result set will be returned as an object)
     * @return mixed
     */
    public function row(string $query, array $params = [], bool $return_array = true): mixed
    {

        $this->executeQuery($query, $params);

        if ($return_array) {
            $return = $this->stmt->fetch(PDO::FETCH_ASSOC);
        } else {
            $return = $this->stmt->fetch(PDO::FETCH_OBJ);
        }

        $this->recordDuration();

        return $return;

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

        $this->executeQuery($query, $params);

        $return = $this->stmt->fetchColumn();

        $this->recordDuration();

        return $return;

    }

    /**
     * Returns a query builder for the given table, using the current database connection.
     *
     * The duration of each query it executes is recorded, and included in
     * getQueryTime() and getTotalQueries() for the current connection.
     *
     * NOTE: The query builder sets PDO::ATTR_ERRMODE to PDO::ERRMODE_EXCEPTION on the connection.
     *
     * @param string $table
     * @return Query
     */
    public function table(string $table): Query
    {

        $db_name = $this->current_db_name;

        $query = new Query($this->getCurrentConnection(), function (float $duration) use ($db_name): void {
            $this->addQueryTime($db_name, $duration);
        });

        return $query->table($table);

    }

    /**
     * Builds a WHERE clause from an array of conditions (where key = value).
     *
     * @param array $conditions (Modified to only include values which require a placeholder)
     * @param string $raw_query (Legacy raw query)
     * @return string
     */
    private function buildWhere(array &$conditions, string &$raw_query): string
    {

        if (empty($conditions)) {
            return '';
        }

        $query = ' WHERE ';

        $raw_query .= ' WHERE ';

        foreach ($conditions as $k => $v) {

            if ($v === null) {

                $query .= $k . ' IS NULL AND ';
                $raw_query .= $k . ' IS NULL AND ';
                unset($conditions[$k]);

            } else {

                $query .= $k . '=? AND ';
                $raw_query .= $k . '=' . (is_scalar($v) ? $v : '') . ' AND ';

            }

        }

        $raw_query = substr($raw_query, 0, -5); // Remove trailing " AND "

        return substr($query, 0, -5);

    }

    /**
     * Inserts a new row.
     *
     * @param string $table
     * @param array $values
     * @param bool $overwrite (Overwrite preexisting values if they exist)
     * @return bool
     */
    public function insert(string $table, array $values, bool $overwrite = true): bool
    {

        $this->reset();

        $query = 'INSERT INTO ' . $table . ' (';

        $query .= implode(', ', array_keys($values));

        $query .= ') VALUES (';

        $raw_query = $query . implode(', ', array_map(function (mixed $value): string {
                return is_scalar($value) ? (string)$value : '';
            }, $values));

        $query .= implode(', ', array_fill(0, count($values), '?'));

        $query .= ')';

        $raw_query .= ')';

        if (true === $overwrite) {

            $append = ' ON DUPLICATE KEY UPDATE ';

            foreach (array_keys($values) as $value) {

                $append .= $value . ' = VALUES(' . $value . '), ';

            }

            $append = rtrim($append, ', ');

            $query .= $append;

            $raw_query .= $append;

        }

        $return = $this->executeBuiltQuery($query, $raw_query, $values);

        $this->recordDuration();

        return $return;

    }

    /**
     * Updates an existing row.
     *
     * @param string $table
     * @param array $values
     * @param array $conditions (Where key = value)
     * @return bool
     */
    public function update(string $table, array $values, array $conditions): bool
    {

        $this->reset();

        $query = 'UPDATE ' . $table . ' SET ';

        $raw_query = $query;

        foreach ($values as $k => $v) {

            if ($v === null) {

                $query .= $k . '= NULL, ';
                $raw_query .= $k . '= NULL, ';
                unset($values[$k]);

            } else {

                $query .= $k . '=?, ';
                $raw_query .= $k . '=' . (is_scalar($v) ? $v : '') . ', ';

            }

        }

        $query = rtrim($query, ', ');

        $raw_query = rtrim($raw_query, ', ');

        if (empty($conditions)) { // Not updating all rows is intentional (results in an invalid query, as in previous versions)
            $query .= ' WHERE';
            $raw_query .= ' WHERE';
        } else {
            $query .= $this->buildWhere($conditions, $raw_query);
        }

        $placeholders = array_values($values);

        foreach ($conditions as $condition) {
            $placeholders[] = $condition;
        }

        $this->executeBuiltQuery($query, $raw_query, $placeholders);

        $this->recordDuration();

        return $this->stmt->rowCount() > 0; // Return bool if rows were actually updated

    }

    /**
     * Deletes row(s).
     *
     * NOTE: Leaving the $conditions array empty will delete all rows of the table, so use with caution!
     * Use Db::ALL_ROWS as the $conditions to make this explicit (which is required in v6).
     *
     * For this reason, the $conditions array must be passed to this method as an added precaution.
     *
     * @param string $table
     * @param array $conditions (Where key = value)
     * @return bool
     */
    public function delete(string $table, array $conditions): bool
    {

        $this->reset();

        /** @noinspection SqlWithoutWhere */

        $query = 'DELETE FROM ' . $table;

        $raw_query = $query;

        $query .= $this->buildWhere($conditions, $raw_query);

        $this->executeBuiltQuery($query, $raw_query, $conditions);

        $this->recordDuration();

        return $this->stmt->rowCount() > 0; // Return bool if rows were actually deleted

    }

    /**
     * Returns number of rows in a table that matches given conditions.
     *
     * @param string $table
     * @param array $conditions (Where key = value)
     * @return int
     */
    public function count(string $table, array $conditions = []): int
    {

        $this->reset();

        $query = 'SELECT COUNT(*) FROM ' . $table;

        $raw_query = $query;

        $query .= $this->buildWhere($conditions, $raw_query);

        $this->executeBuiltQuery($query, $raw_query, $conditions);

        $return = (int)$this->stmt->fetchColumn();

        $this->recordDuration();

        return $return;

    }

    /**
     * Checks if rows exist in a table that matches given conditions.
     *
     * @param string $table
     * @param array $conditions (Where key = value)
     * @return bool
     *
     */
    public function exists(string $table, array $conditions = []): bool
    {

        $this->reset();

        $query = 'SELECT 1 FROM ' . $table;

        $raw_query = $query;

        $query .= $this->buildWhere($conditions, $raw_query) . ' LIMIT 1';

        $raw_query .= ' LIMIT 1';

        $this->executeBuiltQuery($query, $raw_query, $conditions);

        $return = $this->stmt->fetchColumn() !== false;

        $this->recordDuration();

        return $return;

    }

    /**
     * Returns sum of column in a table that matches given conditions.
     *
     * @param string $table
     * @param string $column
     * @param array $conditions (Where key = value)
     * @return int
     */
    public function sum(string $table, string $column, array $conditions = []): int
    {

        $this->reset();

        $query = 'SELECT SUM(' . $column . ') FROM ' . $table;

        $raw_query = $query;

        $query .= $this->buildWhere($conditions, $raw_query);

        $this->executeBuiltQuery($query, $raw_query, $conditions);

        $return = (int)$this->stmt->fetchColumn();

        $this->recordDuration();

        return $return;

    }

    /*
     * |--------------------------------------------------------------------------
     * | Transactions
     * |--------------------------------------------------------------------------
     */

    /**
     * Executes a callback within a transaction on the current database connection.
     *
     * The callback receives this Db instance, and its return value is returned.
     * The transaction is committed if the callback returns, or rolled back if it throws,
     * in which case the exception is rethrown.
     *
     * The transaction is committed or rolled back on the connection it began on,
     * and the current connection is restored afterward, even if useConnection() was used within the callback.
     *
     * @param callable $callback
     * @return mixed
     * @throws Throwable
     */
    public function transaction(callable $callback): mixed
    {

        $db_name = $this->current_db_name;

        $pdo = $this->getCurrentConnection();

        $pdo->beginTransaction();

        try {

            $result = $callback($this);

            $pdo->commit();

            return $result;

        } catch (Throwable $e) {

            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }

            throw $e;

        } finally {

            $this->current_db_name = $db_name;

        }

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
        return self::$db_connections[$this->current_db_name]->beginTransaction();
    }

    /**
     * Commits a transaction.
     *
     * @return bool
     */
    public function commitTransaction(): bool
    {
        return self::$db_connections[$this->current_db_name]->commit();
    }

    /**
     * Cancels a transaction which has begun, and rolls back any modifications
     * since the transaction began.
     *
     * @return bool
     */
    public function rollbackTransaction(): bool
    {
        return self::$db_connections[$this->current_db_name]->rollback();
    }

    /**
     * Checks if a transaction is currently active on the current database connection.
     *
     * @return bool
     */
    public function inTransaction(): bool
    {
        return self::$db_connections[$this->current_db_name]->inTransaction();
    }

    /*
     * |--------------------------------------------------------------------------
     * | Query information
     * |--------------------------------------------------------------------------
     */

    /**
     * Returns the last query.
     *
     * Including parameters is for debugging purposes only, and the result should never be executed.
     * Parameters are quoted using the connection the query was executed on,
     * and placeholders within quoted strings and identifiers (such as '12:30') are not replaced.
     *
     * @param bool $include_parameters (Insert properly quoted parameters into the query)
     * @return string
     */
    public function toSql(bool $include_parameters = false): string
    {

        if ($include_parameters && isset(self::$db_connections[$this->last_db_name])) {
            return Interpolator::interpolate(self::$db_connections[$this->last_db_name], $this->sql, $this->parameters);
        }

        return $this->sql;

    }

    /**
     * Returns the parameters of the last query.
     *
     * @return array
     */
    public function getParameters(): array
    {
        return $this->parameters;
    }

    /**
     * Returns last raw query, with unquoted parameters inserted.
     *
     * @return string
     * @deprecated Deprecated in favor of toSql()
     */
    public function getLastQuery(): string
    {
        return $this->raw_query;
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
        return self::$db_connections[$this->current_db_name]->lastInsertId();
    }

    /**
     * Add query time to be tracked using getQueryTime and getTotalQueries.
     * This is helpful to track queries using the query builder.
     *
     * @param string $db_name
     * @param float $duration (Microseconds as float)
     * @return void
     * @deprecated Deprecated in favor of table(), which records the duration of query builder queries automatically
     */
    public function setQueryTime(string $db_name, float $duration = 0): void
    {
        $this->addQueryTime($db_name, $duration);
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
            return round((float)array_sum($this->query_times), $decimals);
        }

        return round((float)($this->query_times[$db_name] ?? 0), $decimals);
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
            return (int)array_sum($this->query_counts);
        }

        return $this->query_counts[$db_name] ?? 0;

    }

}
