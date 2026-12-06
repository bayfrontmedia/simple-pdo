# Documentation: Query builder

Simple PDO includes a helpful query builder which you may choose to utilize.
A query builder is useful to dynamically create queries, 
such as for an API to create a query based on the URL query string.

- [Usage](#usage)
- [Public methods](#public-methods)
- [Examples](#examples)

## Usage

The easiest way to create a query builder is with the `table` method of a [Db](README.md#table) instance.
It uses the current connection, and records the duration of each query it executes:

```php
$query = $db->table('items'); // $db as a Db instance
```

A query builder can also be created with a `PDO` instance.
For more information on creating a `PDO` instance, [see PDO](pdo.md).
An optional callback receives the duration in seconds of each executed query:

```php
use Bayfront\SimplePdo\Query;

$query = new Query($pdo); // $pdo as a PDO instance

$query = new Query($pdo, function (float $duration): void {
    // Log the duration
});
```

A failed query throws a `Bayfront\SimplePdo\Exceptions\QueryException`.
The original `PDOException` is available using `getPrevious()`, and should only be logged, never displayed.

## Enums

Operators, conditions and aggregate functions are defined by the following enums.
Wherever they are used, their string value (such as `eq` or `OR`) can also be used,
which is useful when building a query from a URL query string.

- `Bayfront\SimplePdo\Operator`: Used by [where](#where) and [orWhere](#orwhere)
- `Bayfront\SimplePdo\Condition`: Used by [startGroup](#startgroup) (`Condition::AND` and `Condition::OR`)
- `Bayfront\SimplePdo\Aggregate`: Used by [aggregate](#aggregate)

## Public methods

**Build query**

- [reset](#reset)
- [raw](#raw)
- [table](#table)
- [distinct](#distinct)
- [innerJoin](#innerjoin)
- [leftjoin](#leftjoin)
- [rightjoin](#rightjoin)
- [select](#select)
- [where](#where)
- [orWhere](#orwhere)
- [startGroup](#startgroup)
- [endGroup](#endgroup)
- [groupBy](#groupby)
- [orderBy](#orderby)
- [orderByRand](#orderbyrand)
- [limit](#limit)
- [offset](#offset)

**Fetch results**

- [get](#get)
- [cursor](#cursor)
- [row](#row)
- [single](#single)
- [aggregate](#aggregate)

**Query information**

- [toSql](#tosql)
- [getParameters](#getparameters)

<hr />

### reset

**Description:**

Clear all query data so the instance can be used to build a new query.
To reuse a partially built query, use `clone` instead.

**Parameters:**

- None

**Returns:**

- (self)

<hr />

### raw

**Description:**

Mark a string as a raw SQL expression, such as a MySQL function (e.g. `NOW()`).

It will be injected into the query as-is, so it must **never** contain user input.
Bound values are not supported.

Can be used in [select](#select), [where](#where) (as the column or value), [groupBy](#groupby) and [orderBy](#orderby).

This is a static method.

**Parameters:**

- `$sql` (string)

**Returns:**

- (`Bayfront\SimplePdo\Raw`)

**Example:**

```php
use Bayfront\SimplePdo\Operator;
use Bayfront\SimplePdo\Query;

$query->table('items')
    ->where('created_at', Operator::GREATER_THAN, Query::raw('DATE_SUB(NOW(), INTERVAL 1 DAY)'))
    ->get();
```

<hr />

### table

**Description:**

Define the table to query.

An alias can be used with the format of `table alias` or `table AS alias`.

All table and column names used by the query builder must be valid identifiers
(letters, numbers, `_` and `$`, not starting with a number, with `.` separating the table from the column).
They are quoted automatically, and a `QueryException` is thrown for anything else.

Columns without a table name are prefixed with the table (or its alias) defined here.
When using joins, columns of the joined tables must include the table name, such as `vendors.name`.

**Parameters:**

- `$table` (string)

**Returns:**

- (self)

**Throws:**

- `Bayfront\SimplePdo\Exceptions\QueryException`

<hr />

### distinct

**Description:**

Add a `DISTINCT` clause to the query.

**Parameters:**

- None

**Returns:**

- (self)

<hr />

### innerJoin

**Description:**

Add `INNER JOIN` clause to the query.

Additional conditions are bound as parameters:

- A `null` value checks for `IS NULL`
- An array value checks for `IN`
- Any other value checks for equality

**Parameters:**

- `$table` (string)
- `$col1` (string)
- `$col2` (string)
- `$conditions = []` (array): Additional conditions joined with `AND`, as `column => value`

**Returns:**

- (self)

**Throws:**

- `Bayfront\SimplePdo\Exceptions\QueryException`

<hr />

### leftJoin

**Description:**

Add `LEFT JOIN` clause to the query.

Additional conditions are bound as parameters:

- A `null` value checks for `IS NULL`
- An array value checks for `IN`
- Any other value checks for equality

**Parameters:**

- `$table` (string)
- `$col1` (string)
- `$col2` (string)
- `$conditions = []` (array): Additional conditions joined with `AND`, as `column => value`

**Returns:**

- (self)

**Throws:**

- `Bayfront\SimplePdo\Exceptions\QueryException`

**Example:**

```php
$query->leftJoin('vendors', 'items.vendor_id', 'vendors.id', [
    'vendors.deleted_at' => null,
    'vendors.tenant_id' => 5
]);
```

<hr />

### rightJoin

**Description:**

Add `RIGHT JOIN` clause to the query.

Additional conditions are bound as parameters:

- A `null` value checks for `IS NULL`
- An array value checks for `IN`
- Any other value checks for equality

**Parameters:**

- `$table` (string)
- `$col1` (string)
- `$col2` (string)
- `$conditions = []` (array): Additional conditions joined with `AND`, as `column => value`

**Returns:**

- (self)

**Throws:**

- `Bayfront\SimplePdo\Exceptions\QueryException`

<hr />

### select

**Description:**

Define column(s) to select.

If the column type is `JSON`, keys from within the JSON string can be selected with the format of `COLUMN->KEY`.
The field will be returned as a multidimensional array.
JSON fields which do not exist are returned with a value of `null`.

Aliases can be used with the format of `column alias` or `column AS alias`.
Aliases can then be used with [groupBy](#groupby) and [orderBy](#orderby), but not [where](#where), as MySQL does not allow it.

`*` or `table.*` can be used to select all columns.
If no columns are selected, all columns will be returned.

**Parameters:**

- `$columns` (string|array|Raw)

**Returns:**

- (self)

**Throws:**

- `Bayfront\SimplePdo\Exceptions\QueryException`

<hr />

### where

**Description:**

Adds a `WHERE/AND WHERE` clause to the query.

If the column type is `JSON`, keys from within the JSON string can be searched with the format of `COLUMN->KEY`.
JSON fields which do not exist are treated as `null`.

The operator can be an `Operator` enum, or its string value:

- `eq` (equals)
- `!eq` (does not equal)
- `lt` (less than)
- `gt` (greater than)
- `le` (less than or equal to)
- `ge` (greater than or equal to)
- `sw` (starts with)
- `!sw` (does not start with)
- `isw` (starts with - case-insensitive)
- `!isw` (does not start with - case-insensitive)
- `ew` (ends with)
- `!ew` (does not end with)
- `iew` (ends with - case-insensitive)
- `!iew` (does not end with - case-insensitive)
- `has` (has)
- `!has` (does not have)
- `ihas` (has - case-insensitive)
- `!ihas` (does not have - case-insensitive)
- `in` (in)
- `!in` (not in)
- `null` (is null)
- `!null` (is not null)

The `in` and `!in` operators accept an array, a single value, or a string of comma-separated values.
Comma-separated values are trimmed, and empty values are removed.
A `QueryException` is thrown if there are no values.

The `null` and `!null` operators accept one of two values: `true` and `false` (or a boolean).
The `VALUE_*` constants can be used for this purpose.

The `eq` and `!eq` operators with a `null` value will check for `IS NULL` and `IS NOT NULL`.

Wildcard characters (`%` and `_`) within a value used with the starts with, ends with and has operators are matched literally.

The starts with, ends with and has operators compare binary values, so they are case-sensitive.
The case-insensitive versions (`isw`, `iew` and `ihas`) use the collation of the column,
so they are only case-insensitive when the column uses a case-insensitive collation (such as `utf8mb4_0900_ai_ci`, the MySQL default).

> **NOTE:** These operators cannot use an index for case-sensitive matching unless the column already uses a binary collation (such as `utf8mb4_bin`).

The column and value can be a raw expression, such as a MySQL function, by using [raw](#raw).

> **NOTE:** Raw expressions are injected into the query as-is, so they must never contain user input.
> Any other value is bound as a parameter, even if it looks like a function.

**Parameters:**

- `$column` (string|Raw)
- `$operator` (Operator|string)
- `$value` (mixed)

**Returns:**

- (self)

**Throws:**

- `Bayfront\SimplePdo\Exceptions\QueryException`

<hr />

### orWhere

**Description:**

Adds an `OR/AND OR` clause to the query.

See [where](#where).

**Parameters:**

- `$column` (string|Raw)
- `$operator` (Operator|string)
- `$value` (mixed)

**Returns:**

- (self)

**Throws:**

- `Bayfront\SimplePdo\Exceptions\QueryException`

<hr />

### startGroup

**Description:**

Start new clause with opening parentheses.

The `$condition` must be a `Condition` enum, or one of `AND` or `OR`.
When the group is the first item of the `WHERE` clause or of another group, the `$condition` is not used.

Every group must contain at least one condition, and must be ended with [endGroup](#endgroup).
Otherwise, a `QueryException` is thrown.

**Parameters:**

- `$condition` (Condition|string): `AND`/`OR`

**Returns:**

- (self)

**Throws:**

- `Bayfront\SimplePdo\Exceptions\QueryException`

<hr />

### endGroup

**Description:**

End clause with closing parentheses.

**Parameters:**

- None

**Returns:**

- (self)

**Throws:**

- `Bayfront\SimplePdo\Exceptions\QueryException`: If there is no group to end, or the group has no conditions

<hr />

### groupBy

**Description:**

Adds a `GROUP BY` clause.

Aliases defined in [select](#select) can be used.

**Parameters:**

- `$columns` (array): Columns, or [raw](#raw) expressions

**Returns:**

- (self)

**Throws:**

- `Bayfront\SimplePdo\Exceptions\QueryException`

<hr />

### orderBy

**Description:**

Adds an `ORDER BY` clause.

Values in the `$columns` array without a prefix or prefixed with a `+` will be ordered ascending.
Values in the `$columns` array prefixed with a `-` will be ordered descending.

If the column type is `JSON`, keys from within the JSON string can be ordered with the format of `COLUMN->KEY`.
JSON fields which do not exist are treated as `null`.

Aliases defined in [select](#select) can be used.

[Raw](#raw) expressions will be ordered ascending.

**Parameters:**

- `$columns` (array)

**Returns:**

- (self)

**Throws:**

- `Bayfront\SimplePdo\Exceptions\QueryException`

<hr />

### orderByRand

**Description:**

Adds an `ORDER BY RAND()` clause.

> **NOTE:** MySQL must read and sort every matching row to do this, so it should be avoided with large tables.

**Parameters:**

- None

**Returns:**

- (self)

<hr />

### limit

**Description:**

Adds a `LIMIT` clause.

**Parameters:**

- `$limit` (int): Must not be negative

**Returns:**

- (self)

**Throws:**

- `Bayfront\SimplePdo\Exceptions\QueryException`

<hr />

### offset

**Description:**

Adds an `OFFSET` clause.

A [limit](#limit) must also be defined, or a `QueryException` is thrown when the query is built.

**Parameters:**

- `$offset` (int): Must not be negative

**Returns:**

- (self)

**Throws:**

- `Bayfront\SimplePdo\Exceptions\QueryException`

<hr />

### get

**Description:**

Get the result set from a table.

**Parameters:**

- None

**Returns:**

- (array)

**Throws:**

- `Bayfront\SimplePdo\Exceptions\QueryException`

<hr />

### cursor

**Description:**

Get the result set from a table, one row at a time as a `Generator`.

> **NOTE:** To avoid buffering the entire result set in memory, the `PDO` connection
> must be created with `Pdo\Mysql::ATTR_USE_BUFFERED_QUERY` set to `false`.

**Parameters:**

- None

**Returns:**

- (Generator)

**Throws:**

- `Bayfront\SimplePdo\Exceptions\QueryException`

<hr />

### row

**Description:**

Get a single row from a table, or `false` if not existing.

**Parameters:**

- None

**Returns:**

- (array|false)

**Throws:**

- `Bayfront\SimplePdo\Exceptions\QueryException`

<hr />

### single

**Description:**

Get a single column of a single row of a table, or `false` if not existing.
If more than one field was defined by [select](#select), the first field will be returned.

**Parameters:**

- None

**Returns:**

- (mixed)

**Throws:**

- `Bayfront\SimplePdo\Exceptions\QueryException`

<hr />

### aggregate

**Description:**

Return calculation of an aggregate function.

Available aggregate functions are:

- `AVG`
- `AVG_DISTINCT`
- `COUNT`
- `COUNT_DISTINCT`
- `MAX`
- `MIN`
- `SUM`
- `SUM_DISTINCT`

The aggregate can be an `Aggregate` enum, or its string value.

The query's `ORDER BY`, `LIMIT` and `OFFSET` clauses are not used,
and a `QueryException` is thrown if the query has a `GROUP BY` clause.

The value is returned as provided by the database, so no precision is lost.
MySQL returns `COUNT` as an integer, and `SUM` and `AVG` of exact values (such as `DECIMAL` or `INT` columns) as a string.
`null` is returned when there are no values, such as the `SUM` of no rows.

**Parameters:**

- `$aggregate` (Aggregate|string): `Aggregate` enum, or its string value
- `$column = '*'` (string): `*` can only be used with `COUNT`

**Returns:**

- (int|float|string|null): `null` when there are no values

**Throws:**

- `Bayfront\SimplePdo\Exceptions\QueryException`

<hr />

### toSql

**Description:**

Returns the query as currently built, optionally with its parameters inserted.

Including parameters is for debugging purposes only, and the result should never be executed.

**Parameters:**

- `$include_parameters = false` (bool): Insert parameters into the query

**Returns:**

- (string)

**Throws:**

- `Bayfront\SimplePdo\Exceptions\QueryException`

<hr />

### getParameters

**Description:**

Returns all query parameters, in the order they appear in the query.

**Parameters:**

- None

**Returns:**

- (array)

## Examples

Select all records from `items` table:

```php
$results = $query->table('items')
    ->select('*')
    ->get();
```

<hr />

Select all records from `items` table where `price` is greater than `20.00`:

```php
use Bayfront\SimplePdo\Operator;

$results = $query->table('items')
    ->select('*')
    ->where('price', Operator::GREATER_THAN, '20.00')
    ->get();
```

<hr />

Select `name`, `color`, `quantity`, `supplier->location` and `supplier->email` as `supplier_email` records from `items` table where `price` is greater than `20.00` and `supplier->name` starts with `a`:

```php
use Bayfront\SimplePdo\Operator;

$results = $query->table('items')
    ->select([
        'name',
        'color',
        'quantity',
        'supplier->location',
        'supplier->email AS supplier_email'
    ])
    ->where('price', Operator::GREATER_THAN, '20.00')
    ->where('supplier->name', Operator::STARTS_WITH, 'a')
    ->get();
```

This example represents a column named `supplier` with type of `json`.

<hr />

Select up to 10 results for `name`, `color`, `quantity` from `items` table where `description` contains the word "fluffy", and the price is less than `50.00`, ordered by `name` descending.
Also, get the total number of rows found for the query.

```php
use Bayfront\SimplePdo\Aggregate;
use Bayfront\SimplePdo\Operator;

$results = $query->table('items')
    ->select([
        'name',
        'color',
        'quantity'
    ])
    ->where('description', Operator::HAS, 'fluffy')
    ->where('price', Operator::LESS_THAN, '50.00')
    ->orderBy([
        '-name'
    ])
    ->limit(10)
    ->get();

$total_count = $query->aggregate(Aggregate::COUNT);
```

<hr />

Select the name from `items` where `price` is greater than `20.00` 
or where `price` is less than `5.00` and quantity is less than `10` (using clause groups):

```php
use Bayfront\SimplePdo\Condition;
use Bayfront\SimplePdo\Operator;

$results = $query->table('items')
    ->select([
        'name'
    ])
    ->where('price', Operator::GREATER_THAN, '20.00')
    ->startGroup(Condition::OR)
    ->where('price', Operator::LESS_THAN, '5.00')
    ->where('quantity', Operator::LESS_THAN, 10)
    ->endGroup()
    ->get();
```

<hr />

Example using `LEFT JOIN`.
Columns of joined tables must include the table name:

```php
use Bayfront\SimplePdo\Aggregate;
use Bayfront\SimplePdo\Operator;

$results = $query->table('items')
    ->leftJoin('vendors', 'items.vendor_id', 'vendors.id')
    ->select([
        'vendors.name',
        'items.name',
        'items.color',
        'items.quantity'
    ])
    ->where('items.description', Operator::HAS, 'fluffy')
    ->where('items.price', Operator::LESS_THAN, '50.00')
    ->orderBy([
        'vendors.name',
        '-items.name'
    ])
    ->limit(10)
    ->get();

$total_count = $query->aggregate(Aggregate::COUNT);
```