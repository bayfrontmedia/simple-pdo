# Documentation: Query builder

Simple PDO includes a helpful query builder which you may choose to utilize.
A query builder is useful to dynamically create queries, 
such as for an API to create a query based on the URL query string.

- [Usage](#usage)
- [Public methods](#public-methods)
- [Examples](#examples)

## Usage

The query builder requires a `PDO` instance to be passed to the constructor.
For more information on creating a `PDO` instance, [see PDO](pdo.md).

```php
use Bayfront\SimplePdo\Query;

$query = new Query($pdo); // $pdo as a PDO instance
```

An optional callback can be passed as the second parameter, which receives the duration in seconds (`float`)
of each executed query.

When using the [Db](README.md) class, its [table](README.md#table) method returns a `Query` instance 
for the current database connection, whose query durations are included in 
[getQueryTime](README.md#getquerytime) and [getTotalQueries](README.md#gettotalqueries):

```php
$results = $db->table('items')->where('qty', 'gt', 0)->get();
```

### Strict mode

Strict mode is recommended when any part of a query (such as a column, sort order or value) may come from user input.
In strict mode:

- Values passed to [where](#where) and [orWhere](#orwhere) are always bound as parameters. 
Strings which look like MySQL functions are not injected into the query; use [raw](#raw) instead.
- Table and column names must be valid identifiers (letters, numbers, `_` and `$`, not starting with a number, 
with `.` separating the table from the column).
An invalid column passed to [where](#where) or [orWhere](#orwhere) throws a `QueryException`.
Any other invalid table or column (such as in [select](#select) or [orderBy](#orderby)) throws a `PDOException`
when the query is executed, as the methods used to build the query do not throw exceptions.
JSON keys (`COLUMN->KEY`) and aliases (`column AS alias`) are still supported.
Functions and expressions in column positions must use [raw](#raw).
- When the query is executed, integer and boolean parameters are bound as integers (and `null` as `NULL`),
instead of binding all parameters as strings. In MySQL, comparing a string column to an integer 
(such as `where('code', 'eq', 0)`) then compares numerically, so pass strings when querying string columns.

Strict mode matches the behavior of Simple PDO v6.
It can be enabled for a single query using [strict](#strict), or by default using [setStrictDefault](#setstrictdefault).

```php
Query::setStrictDefault(true); // All subsequently created queries
```

## Public methods

**Configuration**

- [strict](#strict)
- [isStrict](#isstrict)
- [setStrictDefault](#setstrictdefault)
- [reset](#reset)
- [raw](#raw)

**Build query**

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
- [toSql](#tosql)
- [getParameters](#getparameters)
- [getLastQuery](#getlastquery) (deprecated)
- [getLastParameters](#getlastparameters) (deprecated)
- [aggregate](#aggregate)
- [getTotalRows](#gettotalrows) (deprecated)

<hr />

### strict

**Description:**

Enable or disable [strict mode](#strict-mode) for this query.

Strict mode must be enabled before building the query, as previously added clauses are not validated.

**Parameters:**

- `$strict = true` (bool)

**Returns:**

- (self)

<hr />

### isStrict

**Description:**

Is [strict mode](#strict-mode) enabled for this query?

**Parameters:**

- (None)

**Returns:**

- (bool)

<hr />

### setStrictDefault

**Description:**

Static method to set whether [strict mode](#strict-mode) is enabled by default for all subsequently created queries,
including those created by [Db->table()](README.md#table).

**Parameters:**

- `$strict` (bool)

**Returns:**

- (void)

<hr />

### reset

**Description:**

Clear all query data so the instance can be used to build a new query.

Strict mode and the `$on_execute` callback are kept.
To reuse a partially built query, use `clone` instead.

**Parameters:**

- (None)

**Returns:**

- (self)

<hr />

### raw

**Description:**

Static method to mark a string as a raw SQL expression, such as a MySQL function (e.g. `NOW()`).

It will be injected into the query as-is, so it must **never** contain user input.

A `Raw` instance can be used:

- As a column within the array of columns passed to [select](#select), [groupBy](#groupby) and [orderBy](#orderby)
- As the value of [where](#where) and [orWhere](#orwhere)
- As a value of the `$conditions` of [innerJoin](#innerjoin), [leftJoin](#leftjoin) and [rightJoin](#rightjoin)

**Parameters:**

- `$sql` (string)

**Returns:**

- (`Bayfront\SimplePdo\Raw`)

**Example:**

```php
$query->table('items')
    ->select(['id', Query::raw('COUNT(*) AS total')])
    ->where('created_at', 'lt', Query::raw('NOW() - INTERVAL 1 DAY'))
    ->groupBy(['id'])
    ->orderBy(['-total']);
```

<hr />

### table

**Description:**

Define the table to query.

An alias can be used with the format of `table alias` or `table AS alias`,
in which case columns without a table name are prefixed with the alias.

**Parameters:**

- `$table` (string)

**Returns:**

- (self)

<hr />

### distinct

**Description:**

Add a `DISTINCT` clause to the query.

**Parameters:**

- (none)

**Returns:**

- (self)

<hr />

### innerJoin

**Description:**

Add `INNER JOIN` clause to the query.

Additional conditions (joined with `AND`, as `column => value`) are bound as parameters:

- A `null` value checks for `IS NULL`
- An array value checks for `IN` (an empty array matches no rows)
- A [raw](#raw) value is injected as-is
- Any other value checks for equality

**Parameters:**

- `$table` (string)
- `$col1` (string)
- `$col2` (string)
- `$conditions = []` (array)

**Returns:**

- (self)

<hr />

### leftJoin

**Description:**

Add `LEFT JOIN` clause to the query.

Additional conditions (joined with `AND`, as `column => value`) are bound as parameters:

- A `null` value checks for `IS NULL`
- An array value checks for `IN` (an empty array matches no rows)
- A [raw](#raw) value is injected as-is
- Any other value checks for equality

**Parameters:**

- `$table` (string)
- `$col1` (string)
- `$col2` (string)
- `$conditions = []` (array)

**Returns:**

- (self)

<hr />

### rightJoin

**Description:**

Add `RIGHT JOIN` clause to the query.

Additional conditions (joined with `AND`, as `column => value`) are bound as parameters:

- A `null` value checks for `IS NULL`
- An array value checks for `IN` (an empty array matches no rows)
- A [raw](#raw) value is injected as-is
- Any other value checks for equality

**Parameters:**

- `$table` (string)
- `$col1` (string)
- `$col2` (string)
- `$conditions = []` (array)

**Returns:**

- (self)

<hr />

### select

**Description:**

Define column(s) to select.

If the column type is `JSON`, keys from within the JSON string can be selected with the format of `COLUMN->KEY`.
The field will be returned as a multidimensional array.
JSON fields which do not exist are returned with a value of `null`.

An alias can be used with the format of `column AS alias`. In [strict mode](#strict-mode), it can be used by [orderBy](#orderby).

Raw expressions can be selected by including a [raw](#raw) instance in the array of columns.

If no columns are selected, all columns will be selected.

**Parameters:**

- `$columns` (string|array)

**Returns:**

- (self)

<hr />

### where

**Description:**

Adds a `WHERE/AND WHERE` clause to the query.

If the column type is `JSON`, keys from within the JSON string can be searched with the format of `COLUMN->KEY`.
JSON fields which do not exist are treated as `null`.

Available operators are:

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

The `OPERATOR_*` constants can be used for this purpose.

The `in` and `!in` operators accept an array of values, or multiple comma-separated values.

The `null` and `!null` operators accept one of two values: `true` and `false` (as a string or boolean).
The `VALUE_*` constants can be used for this purpose.

A [raw](#raw) value is injected into the query as-is.

> **DEPRECATED:** When not in [strict mode](#strict-mode), a string value consisting of a single call to a supported 
> MySQL function (such as `NOW()` or `DATE_SUB(NOW(), INTERVAL 1 DAY)`) is injected into the query 
> instead of being bound as a parameter. Use [raw](#raw) instead, as this will be removed in v6.

**Parameters:**

- `$column` (string)
- `$operator` (string)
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

- `$column` (string)
- `$operator` (string)
- `$value` (mixed)

**Returns:**

- (self)

**Throws:**

- `Bayfront\SimplePdo\Exceptions\QueryException`

<hr />

### startGroup

**Description:**

Start new clause with opening parentheses.

The `$condition` must be one of `AND` or `OR`.
The `CONDITION_AND` and `CONDITION_OR` constants can be used for this purpose.

**Parameters:**

- `$condition` (string)

**Returns:**

- (self)

**Throws:**

- `Bayfront\SimplePdo\Exceptions\QueryException`

<hr />

### endGroup

**Description:**

End clause with closing parentheses.

**Parameters:**

- (none)

**Returns:**

- (self)

<hr />

### groupBy

**Description:**

Adds a `GROUP BY` clause.

Raw expressions can be used by including a [raw](#raw) instance in the array of columns.

**Parameters:**

- `$columns` (array)

**Returns:**

- (self)

<hr />

### orderBy

**Description:**

Adds an `ORDER BY` clause.

Values in the `$columns` array without a prefix or prefixed with a `+` will be ordered ascending.
Values in the `$columns` array prefixed with a `-` will be ordered descending.

If the column type is `JSON`, keys from within the JSON string can be ordered with the format of `COLUMN->KEY`.
JSON fields which do not exist are treated as `null`.

In [strict mode](#strict-mode), aliases defined in [select](#select) can be used, and are not prefixed with the table name.
When not in strict mode, columns without a table name are prefixed with it (as in previous versions),
so use a [raw](#raw) value to order by an alias.

Raw expressions can be used by including a [raw](#raw) instance in the array of columns.
They are injected as-is, so must include the sort direction if needed.

**Parameters:**

- `$columns` (array)

**Returns:**

- (self)

<hr />

### orderByRand

**Description:**

Adds an `ORDER BY RAND()` clause.

**Parameters:**

- (None)

**Returns:**

- (self)

<hr />

### limit

**Description:**

Adds a `LIMIT` clause.

**Parameters:**

- `$limit` (int)

**Returns:**

- (self)

<hr />

### offset

**Description:**

Adds an `OFFSET` clause.

**Parameters:**

- `$offset` (int)

**Returns:**

- (self)

<hr />

### get

**Description:**

Get the result set from a table.

**Parameters:**

- (None)

**Returns:**

- (array)

<hr />

### cursor

**Description:**

Get the result set from a table, one row at a time as a `Generator`.
The query is executed when iteration begins.

> **NOTE:** To avoid buffering the entire result set in memory when using MySQL,
> the PDO connection must be created with `PDO::MYSQL_ATTR_USE_BUFFERED_QUERY` set to `false`.

**Parameters:**

- (None)

**Returns:**

- (Generator)

**Example:**

```php
foreach ($query->table('items')->cursor() as $row) {
    // ...
}
```

<hr />

### row

**Description:**

Get a single row from a table, or `false` on failure.

**Parameters:**

- (None)

**Returns:**

- (mixed)

<hr />

### single

**Description:**

Get a single column of a single row of a table, or `false` if not existing.
If more than one field was defined by [select](#select), the first field will be returned.

**Parameters:**

- (None)

**Returns:**

- (mixed)

<hr />

### toSql

**Description:**

Returns the query as currently built.

Including parameters is for debugging purposes only, and the result should never be executed.
Placeholders within quoted strings and identifiers (such as `'12:30'`) are not replaced.

**Parameters:**

- `$include_parameters = false` (bool): Insert properly quoted parameters into the query

**Returns:**

- (string)

<hr />

### getParameters

**Description:**

Returns all query parameters, in the order they appear in the query.

**Parameters:**

- (None)

**Returns:**

- (array)

<hr />

### getLastQuery

**Description:**

Returns last raw query.

This method is deprecated in favor of [toSql](#tosql).

**Parameters:**

- (None)

**Returns:**

- (string)

<hr />

### getLastParameters

**Description:**

Returns last query parameters.

This method is deprecated in favor of [getParameters](#getparameters).

**Parameters:**

- None

**Returns:**

- (array)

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

The `AGGREGATE_*` constants can be used for this purpose.

**Parameters:**

- `$aggregate` (string): Any valid aggregate function
- `$column = '*'` (string)
- `$decimals = 2` (int)

**Returns:**

- (float)

<hr />

### getTotalRows

**Description:**

Returns total number of rows found for the query without limit restrictions.

NOTE: To get the number of rows affected by a `DELETE`, use the [Bayfront\SimplePdo\Db->rowCount()](README.md#rowcount) method.

This method is depreciated in favor of [aggregate](#aggregate).

**Parameters:**

- (None)

**Returns:**

- (int)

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
use Bayfront\SimplePdo\Query;

$results = $query->table('items')
    ->select('*')
    ->where('price', Query::OPERATOR_GREATER_THAN, '20.00')
    ->get();
```

<hr />

Select `name`, `color`, `quantity`, `supplier->location` and `supplier->email` as `supplier_email` 
records from `items` table where `price` is greater than `20.00` and `supplier->name` starts with `a`:

```php
use Bayfront\SimplePdo\Query;

$results = $query->table('items')
    ->select([
        'name',
        'color',
        'quantity',
        'supplier->location',
        'supplier->email AS supplier_email'
    ])
    ->where('price', Query::OPERATOR_GREATER_THAN, '20.00')
    ->where('supplier->name', Query::OPERATOR_STARTS_WITH, 'a')
    ->get();
```

This example represents a column named `supplier` with type of `json`.

<hr />

Select up to 10 results for `name`, `color`, `quantity` from `items` table where `description` 
contains the word "fluffy", and the price is less than `50.00`, ordered by `name` descending.
Also, get the total number of rows found for the query.

```php
use Bayfront\SimplePdo\Query;

$results = $query->table('items')
    ->select([
        'name',
        'color',
        'quantity'
    ])
    ->where('description', Query::OPERATOR_HAS, 'fluffy')
    ->where('price', Query::OPERATOR_LESS_THAN, '50.00')
    ->orderBy([
        '-name'
    ])
    ->limit(10)
    ->get();

$total_count = $query->aggregate($query::AGGREGATE_COUNT);
```

<hr />

Select the name from `items` where `price` is greater than `20.00` 
or where `price` is less than `5.00` and quantity is less than `10` (using clause groups):

```php
use Bayfront\SimplePdo\Query;

$results = $query->table('items')
    ->select([
        'name'
    ])
    ->where('price', Query::OPERATOR_GREATER_THAN, '20.00')
    ->startGroup(Query::CONDITION_OR)
    ->where('price', Query::OPERATOR_LESS_THAN, '5.00')
    ->where('quantity', Query::OPERATOR_LESS_THAN, 10)
    ->endGroup()
    ->get();
```

<hr />

Example using `LEFT JOIN`:

```php
use Bayfront\SimplePdo\Query;

$results = $query->table('items')
    ->leftJoin('vendors', 'items.vendor_id', 'vendors.id')
    ->select([
        'vendors.name',
        'items.name',
        'items.color',
        'items.quantity'
    ])
    ->where('items.description', Query::OPERATOR_HAS, 'fluffy')
    ->where('items.price', Query::OPERATOR_LESS_THAN, '50.00')
    ->orderBy([
        'vendors.name',
        '-items.name'
    ])
    ->limit(10)
    ->get();

$total_count = $query->aggregate($query::AGGREGATE_COUNT);
```