# Documentation

**NOTE:** All exceptions thrown by Simple PDO extend `Bayfront\SimplePdo\Exceptions\SimplePdoException`,
so you can choose to catch exceptions as narrowly or broadly as you like.

Simple PDO is written for MySQL `8.0.19` or newer.

Whether using the Simple PDO `Db` class, or the query builder's `Query` class,
a `PDO` instance is required.

For more information on creating a `PDO` instance, see [PDO](pdo.md).

Simple PDO sets the `PDO::ATTR_ERRMODE` attribute of every `PDO` instance it uses to `PDO::ERRMODE_EXCEPTION`.
A failed query throws a `Bayfront\SimplePdo\Exceptions\QueryException` 
with a generic message which includes the SQLSTATE error code.
The original `PDOException` is available using `getPrevious()`, and should only be logged, never displayed,
as it may contain parts of the query or its values.

Parameters are bound with the most applicable type: integers and booleans as integers, `null` as `NULL`,
and floats, strings and `Stringable` objects as strings. Any other value throws a `QueryException`.
Named parameters can be given with or without a leading `:`.

Table and column names (such as those used with `insert`, `update`, `delete`, `count`, `exists` and `sum`)
must be valid identifiers (letters, numbers, `_` and `$`, not starting with a number, with `.` 
separating the database or table from the column).
They are quoted automatically, and a `Bayfront\SimplePdo\Exceptions\QueryException` is thrown for anything else.

## Query builder

Simple PDO includes a helpful query builder which you may choose to utilize.
Use [table](#table) to create one for the current connection.
For more information, see [query builder](query-builder.md).

## Simple PDO

First, see [getting started](getting-started.md) to create a Simple PDO `Db` instance.
Once an instance is created, you can begin using Simple PDO.

## Public methods

**Database connections**

- [addConnection](#addconnection)
- [useConnection](#useconnection)
- [getConnection](#getconnection)
- [getCurrentConnection](#getcurrentconnection)
- [getCurrentConnectionName](#getcurrentconnectionname)
- [getConnectionNames](#getconnectionnames)
- [connectionExists](#connectionexists)

**Queries**

- [query](#query)
- [select](#select)
- [row](#row)
- [single](#single)
- [table](#table)
- [insert](#insert)
- [update](#update)
- [delete](#delete)
- [count](#count)
- [exists](#exists)
- [sum](#sum)

**Transactions**

- [transaction](#transaction)
- [beginTransaction](#begintransaction)
- [commitTransaction](#committransaction)
- [rollbackTransaction](#rollbacktransaction)
- [inTransaction](#intransaction)

**Query information**

- [toSql](#tosql)
- [getParameters](#getparameters)
- [rowCount](#rowcount)
- [lastInsertId](#lastinsertid)
- [getQueryTime](#getquerytime)
- [getTotalQueries](#gettotalqueries)

## addConnection

**Description:**

Add a PDO instance.

**Parameters:**

- `$pdo` (PDO)
- `$db_name` (string): Name must be unique
- `$make_current = false` (bool): Use this connection for all subsequent queries

**Returns:**

- (self)

**Throws:**

- `Bayfront\SimplePdo\Exceptions\InvalidDatabaseException`

**Example:**

```php
try {

    $db->addConnection($pdo, 'backup'); // Assuming $pdo is a PDO instance

} catch (InvalidDatabaseException $e) {
    echo $e->getMessage();
}
```

## useConnection

**Description:**

Use a given database connection for all subsequent queries.

**Parameters:**

- `$db_name` (string)

**Returns:**

- (self)

**Throws:**

- `Bayfront\SimplePdo\Exceptions\InvalidDatabaseException`

**Example:**

```php
try {

    $db->useConnection('backup');

} catch (InvalidDatabaseException $e) {
    echo $e->getMessage();
}
```

## getConnection

**Description:**

Returns the raw `PDO` instance of a given database.

**Parameters:**

- `$db_name = ''` (string): Leaving this parameter blank will return the `PDO` instance of the current database

**Returns:**

- (`PDO`)

**Throws:**

- `Bayfront\SimplePdo\Exceptions\InvalidDatabaseException`

**Example:**

```php
try {

    $pdo = $db->getConnection('backup');

} catch (InvalidDatabaseException $e) {
    echo $e->getMessage();
}
```

## getCurrentConnection

**Description:**

Returns the raw `PDO` instance of the current database.

**Parameters:**

- None

**Returns:**

- (`PDO`)

**Example:**

```php
$pdo = $db->getCurrentConnection();
```

## getCurrentConnectionName

**Description:**

Returns name of the current database connection.

**Parameters:**

- None

**Returns:**

- (string)

**Example:**

```php
echo $db->getCurrentConnectionName();
```

## getConnectionNames

**Description:**

Returns array of all database connection names.

**Parameters:**

- None

**Returns:**

- (array)

**Example:**

```php
print_r($db->getConnectionNames());
```

## connectionExists

**Description:**

Checks if a database connection exists with a given name.

**Parameters:**

- `$db_name` (string)

**Returns:**

- (bool)

**Example:**

```php
if ($db->connectionExists('backup')) {
    // Do something
}
```

## query

**Description:**

Execute a query.

Returns the number of rows affected by the query.
When using the `MySql` adapter, rows matched by an `UPDATE` are included even if their values did not change.

**Parameters:**

- `$query` (string)
- `$params = []` (array)

**Returns:**

- (int)

**Throws:**

- `Bayfront\SimplePdo\Exceptions\QueryException`

**Example:**

```php
$db->query("INSERT INTO items (name, description, color, quantity, price) VALUES (:name, :description, :color, :quantity, :price)", [
        'name' => 'Sample item',
        'description' => 'Sample item description',
        'color' => 'blue',
        'quantity' => 5,
        'price' => 49.99
    ]);
```

## select

**Description:**

Returns the result set from a table.

**Parameters:**

- `$query` (string)
- `$params = []` (array)
- `$return_array = true` (bool): When `false`, each row will be returned as an object

**Returns:**

- (array)

**Throws:**

- `Bayfront\SimplePdo\Exceptions\QueryException`

**Example:**

```php
$results = $db->select("SELECT * FROM items WHERE price > :min_price", [
    'min_price' => 20
]);
```

## row

**Description:**

Returns a single row from a table, or `false` if not existing.

**Parameters:**

- `$query` (string)
- `$params = []` (array)
- `$return_array = true` (bool): When `false`, the row will be returned as an object

**Returns:**

- (array|object|false)

**Throws:**

- `Bayfront\SimplePdo\Exceptions\QueryException`

**Example:**

```php
$result = $db->row("SELECT * FROM items WHERE id = :id", [
    'id' => 1
]);
```

## single

**Description:**

Returns a single column from a single row of a table, or `false` if not existing.

**Parameters:**

- `$query` (string)
- `$params = []` (array)

**Returns:**

- (int|float|string|null|false)

**Throws:**

- `Bayfront\SimplePdo\Exceptions\QueryException`

**Example:**

```php
$result = $db->single("SELECT description FROM items WHERE id = :id", [
    'id' => 1
]);
```

## table

**Description:**

Returns a [query builder](query-builder.md) for a table, using the current connection.

The duration of each query it executes is recorded, and available using [getQueryTime](#getquerytime) and [getTotalQueries](#gettotalqueries).

**Parameters:**

- `$table` (string): An alias can be used with the format of `table alias` or `table AS alias`

**Returns:**

- (`Bayfront\SimplePdo\Query`)

**Throws:**

- `Bayfront\SimplePdo\Exceptions\QueryException`

**Example:**

```php
use Bayfront\SimplePdo\Operator;

$results = $db->table('items')
    ->where('price', Operator::GREATER_THAN, 20)
    ->get();
```

## insert

**Description:**

Inserts a new row.

When `$overwrite` is `true`, the values of an existing row with the same primary or unique key are updated instead.

Returns the number of affected rows, as reported by MySQL:
`1` when a row is inserted, and when `$overwrite` is `true`,
`2` when an existing row is updated (or `1` when its values did not change, when using the `MySql` adapter).

Table and column names must be valid identifiers.

**Parameters:**

- `$table` (string)
- `$values` (array): Column => value
- `$overwrite = false` (bool): Overwrite preexisting values if they exist

**Returns:**

- (int)

**Throws:**

- `Bayfront\SimplePdo\Exceptions\QueryException`

**Example:**

```php
$db->insert('items', [
    'name' => 'Some new item',
    'description' => 'A description of the item',
    'color' => 'red',
    'quantity' => 3,
    'price' => 99.99
]);
```

## update

**Description:**

Updates existing row(s).

Returns `true` if any rows matched the conditions.
When using the `MySql` adapter, this includes rows which already had the given values (see [PDO](pdo.md#using-an-adapter)).

To prevent updating all rows by mistake, conditions are required.
To update all rows of the table, use `Db::ALL_ROWS` in place of the conditions.

Table and column names must be valid identifiers.

**Parameters:**

- `$table` (string)
- `$values` (array): Column => value
- `$conditions` (array|string): Where key = value, or `Db::ALL_ROWS` to update all rows

**Returns:**

- (bool)

**Throws:**

- `Bayfront\SimplePdo\Exceptions\QueryException`

**Example:**

```php
$db->update('items', [
    'price' => 89.99
], [
    'id' => 2
]);
```

## delete

**Description:**

Deletes row(s).

Returns `true` if any rows were deleted.

To prevent deleting all rows by mistake, conditions are required.
To delete all rows of the table, use `Db::ALL_ROWS` in place of the conditions.

Table and column names must be valid identifiers.

**Parameters:**

- `$table` (string)
- `$conditions` (array|string): Where key = value, or `Db::ALL_ROWS` to delete all rows

**Returns:**

- (bool)

**Throws:**

- `Bayfront\SimplePdo\Exceptions\QueryException`

**Example:**

```php
$db->delete('items', [
    'id' => 2
]);

$db->delete('items', Db::ALL_ROWS);
```

## count

**Description:**

Returns number of rows in a table that matches given conditions.

**Parameters:**

- `$table` (string)
- `$conditions = []` (array): Where key = value

**Returns:**

- (int)

**Throws:**

- `Bayfront\SimplePdo\Exceptions\QueryException`

**Example:**

```php
$count = $db->count('items', [
    'color' => 'blue'
]);
```

## exists

**Description:**

Checks if rows exist in a table that matches given conditions.

**Parameters:**

- `$table` (string)
- `$conditions = []` (array): Where key = value

**Returns:**

- (bool)

**Throws:**

- `Bayfront\SimplePdo\Exceptions\QueryException`

**Example:**

```php
$exists = $db->exists('items', [
    'color' => 'blue'
]);
```

## sum

**Description:**

Returns sum of column in a table that matches given conditions.

Returns a float if the sum has a fractional part, and `0` if there are no matching rows.

**Parameters:**

- `$table` (string)
- `$column` (string)
- `$conditions = []` (array): Where key = value

**Returns:**

- (int|float)

**Throws:**

- `Bayfront\SimplePdo\Exceptions\QueryException`

**Example:**

```php
$sum = $db->sum('items', 'quantity', [
    'color' => 'blue'
]);
```

## transaction

**Description:**

Execute a callback within a transaction.

The transaction is committed when the callback returns, or rolled back if it throws (and the exception is rethrown).
The transaction uses the current connection, which is restored once the callback finishes.

**Parameters:**

- `$callback` (callable): Receives the `Db` instance

**Returns:**

- (mixed): The value returned by the callback

**Throws:**

- `Bayfront\SimplePdo\Exceptions\TransactionException`
- Anything thrown by the callback, after the transaction is rolled back

**Example:**

```php
$order_id = $db->transaction(function (Db $db): string {

    $db->insert('orders', ['customer_id' => 5]);
    $order_id = $db->lastInsertId();

    $db->update('items', ['order_id' => $order_id], ['cart_id' => 12]);

    return $order_id;

});
```

## beginTransaction

**Description:**

Begins a transaction on the current connection.

Once a transaction has begun, all database modifications across multiple queries will be rolled back if cancelled 
by calling `rollbackTransaction()`.

The transaction is committed or rolled back on the same connection, even if a different connection is used in the meantime.
Using [transaction](#transaction) is recommended, as it commits or rolls back automatically.

**Parameters:**

- None

**Returns:**

- (bool)

**Throws:**

- `Bayfront\SimplePdo\Exceptions\TransactionException`

**Example:**

```php
$db->beginTransaction();
    
// Multiple queries occur here
    
$db->commitTransaction();
```

## commitTransaction

**Description:**

Commits a transaction.

**Parameters:**

- None

**Returns:**

- (bool)

**Throws:**

- `Bayfront\SimplePdo\Exceptions\TransactionException`

## rollbackTransaction

**Description:**

Cancels a transaction which has begun, and rolls back any modifications since the transaction began.

**Parameters:**

- None

**Returns:**

- (bool)

**Throws:**

- `Bayfront\SimplePdo\Exceptions\TransactionException`

## inTransaction

**Description:**

Checks if a transaction is active.

**Parameters:**

- None

**Returns:**

- (bool)

## toSql

**Description:**

Returns the last query executed by this instance, optionally with its parameters inserted.

Queries executed by query builders created with [table](#table) are not included; use their own `toSql()` method.

Including parameters is for debugging purposes only, and the result should never be executed.
Placeholders within quoted strings and identifiers (such as `'12:30'`) are not replaced.

**Parameters:**

- `$include_parameters = false` (bool): Insert parameters into the query

**Returns:**

- (string)

**Example:**

```php
echo $db->toSql(true);
```

## getParameters

**Description:**

Returns the parameters of the last query executed by this instance.

**Parameters:**

- None

**Returns:**

- (array)

**Example:**

```php
print_r($db->getParameters());
```

## rowCount

**Description:**

Returns the number of rows affected by the last statement.

**Parameters:**

- None

**Returns:**

- (int)

**Example:**

```php
echo $db->rowCount();
```

## lastInsertId

**Description:**

Returns the ID of the last inserted row, using the connection the last query was executed on.

**Parameters:**

- None

**Returns:**

- (string)

**Example:**

```php
echo $db->lastInsertId();
```

## getQueryTime

**Description:**

Returns the total time elapsed in seconds for all queries executed for a given database,
including queries executed by query builders created with [table](#table).

**Parameters:**

- `$decimals = 3` (int): Number of decimal points to return
- `$db_name = ''` (string): Leaving this parameter blank will return the time elapsed for all database connections

**Returns:**

- (float)

**Example:**

```php
echo $db->getQueryTime();
```

## getTotalQueries

**Description:**

Returns the total number of queries executed for a given database,
including queries executed by query builders created with [table](#table).

**Parameters:**

- `$db_name = ''` (string): Leaving this parameter blank will return the total queries for all database connections

**Returns:**

- (int)

**Example:**

```php
echo $db->getTotalQueries();
```