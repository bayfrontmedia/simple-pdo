<!--suppress MarkdownUnresolvedLinkLabel -->
# Changelog

All notable changes to this project will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.0.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

- `Added` for new features.
- `Changed` for changes in existing functionality.
- `Deprecated` for soon-to-be removed features.
- `Removed` for now removed features.
- `Fixed` for any bug fixes.
- `Security` in case of vulnerabilities

## [6.0.0] - 2026.12.06

### Added

- Added `Raw` class and `Query::raw()` method to explicitly opt in to raw SQL expressions 
(e.g. MySQL functions) in `select`, `where`, `groupBy` and `orderBy`
- Added `Identifier` class to validate and quote table and column names
- Added `Operator`, `Condition` and `Aggregate` enums, which can be used in place of their string values
- Added `Db::table()` method, which returns a `Query` for the current connection whose query durations 
are recorded by `getQueryTime` and `getTotalQueries`
- Added optional `$on_execute` callback to the `Query` constructor, which receives the duration of each executed query
- Added `Db::ALL_ROWS` constant, which is required to update or delete all rows of a table
- Added `Db::transaction()` method to execute a callback within a transaction, which is committed or rolled back automatically
- Added `Db::inTransaction()` method
- Added `TransactionException`
- Added `reset`, `cursor`, `toSql` and `getParameters` methods to `Query` class
- Added support for table aliases and `AS` aliases (validated and quoted) to the `Query` class. 
Aliases defined in `select` can be used in `groupBy` and `orderBy`
- Added support for arrays and single values with the `in` and `!in` operators, 
and booleans with the `null` and `!null` operators
- Added optional `charset` configuration to `MySql` adapter (default: `utf8mb4`)
- Added support for custom adapters to `DbFactory`, using their fully qualified class name
- Added optional `$conditions` parameter to the `innerJoin`, `leftJoin` and `rightJoin` methods 
of the `Query` class, whose values are bound as parameters
- Added support for starting a group as the first item of another group with `Query::startGroup()`
- Added PHPUnit tests (including MySQL integration tests), PHPStan (level 9) and a GitHub Actions workflow, 
which tests PHP 8.4 and 8.5 with MySQL 8.0 and 8.4

### Changed

- **Breaking:** Simple PDO is now written for MySQL `8.0.19` or newer, and requires the `pdo_mysql` extension
- **Breaking:** Minimum PHP version is now `8.4`
- **Breaking:** Renamed `SimplePDOException` to `SimplePdoException`
- **Breaking:** Removed the `bayfrontmedia/php-array-helpers` dependency
- **Breaking:** Table and column names used by `Db` and `Query` must be valid identifiers, are backtick-quoted, 
and throw `QueryException` otherwise. Functions and expressions in column positions must now use `Query::raw()`
- **Breaking:** Values passed to `Query::where()` are always bound as parameters. 
Strings which look like MySQL functions are no longer injected into the query; use `Query::raw()` instead
- **Breaking:** Failed queries now throw `QueryException` with a generic message (including the SQLSTATE code) 
instead of `PDOException`, which is available using `getPrevious()`
- **Breaking:** Failed transaction methods now throw `TransactionException` instead of `PDOException`. 
`Db::beginTransaction()` throws if a transaction has already begun
- **Breaking:** A transaction is now committed or rolled back on the connection it began on, 
even if a different connection is used in the meantime
- **Breaking:** `Db` connections are now stored per instance, instead of being shared (and disconnected) 
between all instances
- **Breaking:** `Db` and `Query` now set `PDO::ATTR_ERRMODE` to `PDO::ERRMODE_EXCEPTION` on every `PDO` instance they use
- **Breaking:** `Db::insert()` now defaults to `$overwrite = false`, and uses the row alias syntax 
(`AS new_row ON DUPLICATE KEY UPDATE`) instead of the deprecated `VALUES()` function
- **Breaking:** `Db::update()` and `Db::delete()` now throw `QueryException` when no conditions are specified, 
unless `Db::ALL_ROWS` is used
- **Breaking:** `Db::update()` now returns `true` when any rows matched, including rows which already had the given 
values (when using the `MySql` adapter)
- **Breaking:** `Db::sum()` now returns `int|float` instead of truncating to an `int`
- **Breaking:** `Db::select()` now returns an `array`
- **Breaking:** `Db::query()` and `Db::insert()` now return the number of affected rows instead of `true`
- **Breaking:** `Db::row()` now returns `array|object|false` and `Db::single()` returns `int|float|string|null|false` 
instead of `mixed`, which affects classes extending `Db` which override them
- **Breaking:** The starts with, ends with and has operators of `Query` now throw `QueryException` for a `null` value, 
which would otherwise match everything
- **Breaking:** `Db::lastInsertId()` now uses the connection the last query was executed on, instead of the current connection
- **Breaking:** Booleans are now bound as integers by `Db`, consistent with `Query`
- **Breaking:** `Query` operators, conditions and aggregates are now enums. 
The `OPERATOR_*`, `CONDITION_*` and `AGGREGATE_*` constants were removed; their string values can still be used
- **Breaking:** `Query::getLastQuery()` and `Query::getLastParameters()` were renamed to 
`toSql()` and `getParameters()`, as they return the query as currently built
- **Breaking:** `Db::getLastQuery()` and `Db::getLastParameters()` were renamed to 
`toSql()` and `getParameters()`, to match `Query`
- **Breaking:** The protected `Query::getQuery()` method was removed; use `toSql()` instead
- **Breaking:** The `Query`, `DbFactory` and `MySql` classes are now `final`. `Db` can still be extended
- **Breaking:** `Query` now throws `QueryException` when a query is built or executed without a table
- **Breaking:** When a JSON column and one of its keys are both selected with `Query::select()`, 
the column's value is kept and the key is returned with the label `COLUMN->KEY`
- **Breaking:** When JSON columns of different tables with the same name are selected with `Query::select()`, 
their keys are returned under the table and column name (such as `vendors.meta`) instead of overwriting each other
- **Breaking:** `Query::row()` now returns `array|false`
- **Breaking:** The starts with, ends with and has operators of `Query` now match `%` and `_` in values literally, 
using `ESCAPE '!'` so they are not affected by the `NO_BACKSLASH_ESCAPES` SQL mode
- **Breaking:** The case-sensitive operators of `Query` now use `CAST(column AS BINARY)` instead of the 
`BINARY` operator, which is deprecated as of MySQL 8.0.27
- **Breaking:** `Query::where()` with `eq`/`!eq` and a `null` value now uses `IS NULL`/`IS NOT NULL`
- **Breaking:** Comma-separated values used with the `in` and `!in` operators are now trimmed, with empty values removed. 
A `QueryException` is thrown if there are no values
- **Breaking:** `*` can now only be used in `Query::select()`
- **Breaking:** `Query::startGroup()` and `Query::endGroup()` now throw `QueryException` for an invalid condition, 
a group with no conditions, a group which was not ended, or ending a group which was not started
- **Breaking:** `Query::limit()` and `Query::offset()` now throw `QueryException` for negative values, 
and an offset now requires a limit
- **Breaking:** JSON keys used by `Query` are now quoted, so numeric keys (such as `column->0`) are treated as object keys
- **Breaking:** `Query` joins are now added in the order they are defined
- **Breaking:** `Query::aggregate()` no longer uses `ORDER BY`, returns the value as provided by the database 
(`int|float|string|null`) instead of a rounded float, and no longer has a `$decimals` parameter. 
It throws `QueryException` for an invalid aggregate, `*` with an aggregate other than `COUNT`, 
or a query with a `GROUP BY` clause or `distinct()`
- **Breaking:** `MySql` adapter now uses `utf8mb4`, disables emulated prepared statements and multiple statements 
per query, enables `Pdo\Mysql::ATTR_FOUND_ROWS`, defaults to `PDO::FETCH_ASSOC`, rejects `;` in DSN values, 
and validates the type of each configuration value
- **Breaking:** `UnableToConnectException` now has a generic message; the original exception is available 
using `getPrevious()`
- `Db::toSql()` accepts `bool $include_parameters = false` to return the last query with properly quoted 
parameters inserted, for debugging only. Parameters are quoted using the connection the query was executed on, 
and placeholders within quoted strings and identifiers are not replaced
- Named parameters can now be given with or without a leading `:`
- Exception messages which include identifiers or values are now shortened, 
with characters which could be used for markup replaced
- `Query::select()` with no columns now selects all columns
- `Db` and `Query` now use a single class to prepare, bind and execute queries, 
and record query durations (including failed queries)
- `Db` and `Query` now release each statement once its result has been fetched, even if fetching fails
- `Db` now tracks a count and total duration per connection, instead of storing every duration
- `Db` and `Query` now use `hrtime`, typed properties and strict types
- `Query` now builds the `WHERE` clause from a list of conditions, and the JSON result formatting is skipped 
when no JSON keys are selected
- `MySql` adapter configuration errors now include the name of the invalid key
- `DbFactory` configuration errors now shorten the connection name, with characters which could be used for markup replaced
- `DbFactory` now only accepts adapters which implement `AdapterInterface`
- `Db::getQueryTime()` now returns a rounded float

### Removed

- **Breaking:** Removed `Db::setQueryTime()`; use `Db::table()` to record the duration of query builder queries
- **Breaking:** Removed deprecated `Query::getTotalRows()`; use `Query::aggregate()` instead

### Fixed

- Fixed `Db::getQueryTime()` returning a formatted string
- Fixed `Query` qualifying aliases with the table name in `groupBy` and `orderBy`
- Fixed `Query` generating invalid SQL for empty or unended groups, negative limits and offsets, 
and an offset without a limit
- Fixed `Db::toSql()` (formerly `getLastQuery()`) quoting parameters using the current connection 
instead of the one the query was executed on
- Fixed `Query::aggregate()` returning a result (such as a count of `1`) when no table was specified
- Fixed `Query` replacing the value of a selected JSON column when one of its keys was also selected
- Fixed `Db` and `Query` throwing `PDOException` instead of `QueryException`, and not releasing the statement, 
when an error occurred while fetching a result
- Fixed `Query::cursor()` not releasing the statement when the `Generator` is stopped early

## [5.4.5] - 2026.07.17

### Changed

- Updated `exists` method of `Db` class to use `SELECT 1` instead of using the `count` method for better performance

## [5.4.4] - 2026.03.09

### Fixed

- Fixed bug in `match` expression in `bindParams` method of `Db` class 
- Fixed bug in `is_function` method of `Query` class

## [5.4.3] - 2024.12.23

### Added

- Tested up to PHP v8.4.

## [5.4.2] - 2024.11.28

### Added

- Added support for MySQL functions in query builder conditions.

## [5.4.1] - 2024.11.26

### Added

- Added support for `NULL` in values and conditions of `Db` class methods.

## [5.4.0] - 2024.11.08

### Added

- Added `startGroup` and `endGroup` methods.

## [5.3.0] - 2024.10.08

### Added

- Added `groupBy` method.

### Changed

- Updated documentation.

## [5.2.0] - 2024.10.08

### Added

- Added `aggregate` method and related constants.
- Added the following operators:
  - `OPERATOR_STARTS_WITH_INSENSITIVE`
  - `OPERATOR_DOES_NOT_START_WITH_INSENSITIVE`
  - `OPERATOR_ENDS_WITH_INSENSITIVE`
  - `OPERATOR_DOES_NOT_END_WITH_INSENSITIVE`
  - `OPERATOR_HAS_INSENSITIVE`
  - `OPERATOR_DOES_NOT_HAVE_INSENSITIVE`
  - `OPERATOR_NOT_NULL`

### Depreciated

- Depreciated `getTotalRows` method in favor of `aggregate`.

## [5.1.0] - 2024.10.05

### Added

- Added `orWhere` method.

## [5.0.0] - 2024.09.16

### Added

- Added `setQueryTime` method.

### Changed

- Updated method for calculating query durations to be more accurate.
- Updated `getQueryTime` and `getTotalQueries` methods to accept a specific database name.
- Updated `DbFactory::create` method to not require a specific `default` database.

### Removed

- Removed concept of "default" and "current" database in favor of simply using "current".
- Removed `getDefaultConnectionName` method.

## [4.0.1] - 2024.09.10

### Fixed

- Fixed bug in `DbFactory` using old namespace.

## [4.0.0] - 2024.09.10

### Added

- Added `DB_DEFAULT` constant.
- Added `getCurrentConnection` method.
- Added constants to be used with the query builder.
- Added support for multiple `INNER`, `LEFT` and `RIGHT` joins with the query builder.

### Changed

- Renamed `add` method to `addConnection`.
- Renamed `use` method to `useConnection`.
- Renamed `get` method to `getConnection`.
- Renamed `getDefault` method to `getDefaultConnectionName`.
- Renamed `getCurrent` method to `getCurrentConnectionName`.
- Renamed `getConnections` method to `getConnectionNames`.
- Renamed `isConnected` method to `connectionExists`.
- Changed namespace from `Bayfront\PDO` to `Bayfront\SimplePdo`
- Updated documentation.

### Removed

- Removed need for `php-string-helpers` dependency.

## [3.0.0] - 2023.05.10

### Added

- Added ability to select, search and order by `json` data type columns using the query builder.

### Removed

- Removed needless exceptions rethrown on `PDOException`.

## [2.2.0] - 2023.04.21

### Added

- Added ability to utilize some native MySQL functions in the `where` method of the query builder.

## [2.1.0] - 2023.04.21

### Added

- Added `getLastQuery` method for `Query` class.
- Added `getLastParameters` method.

## [2.0.0] - 2023.01.26

### Added

- Added support for PHP 8.

## [1.0.1] - 2022.05.05

### Changed

- Fixed bug in MySQL adapter when passing options.

## [1.0.0] - 2021.01.29

### Added

- Initial release.