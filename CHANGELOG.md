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

## [5.5.0] - 2026.12.07

### Added

- Added `Raw` class and `Query::raw()` method to explicitly opt in to raw SQL expressions (e.g. MySQL functions) 
as a column in `select`, `groupBy` and `orderBy` (within the array of columns), as the value of `where` and `orWhere`, 
and as a value of join conditions
- Added strict mode to the `Query` class (`strict`, `isStrict` and `setStrictDefault` methods), 
in which `where` values are always bound as parameters, and table and column names must be valid identifiers. 
This matches the behavior of v6. In strict mode, integer and boolean parameters are also bound as integers 
(and `null` as `NULL`) instead of strings. To keep the exceptions thrown by existing methods unchanged, 
an invalid column passed to `where` or `orWhere` throws a `QueryException` (as they already did), 
and any other invalid table or column throws a `PDOException` when the query is executed
- Added `Db::table()` method, which returns a `Query` for the current connection whose query durations 
are recorded by `getQueryTime` and `getTotalQueries`
- Added optional `$on_execute` callback to the `Query` constructor, which receives the duration of each executed query
- Added `Db::transaction()` method to execute a callback within a transaction, which is committed or rolled back automatically
- Added `Db::inTransaction()` method
- Added `Db::ALL_ROWS` constant, which can be used with `Db::delete()` to explicitly delete all rows of a table
- Added `toSql` and `getParameters` methods to the `Db` and `Query` classes. 
`toSql(true)` returns the query with properly quoted parameters inserted, for debugging only
- Added `reset` and `cursor` methods to the `Query` class
- Added optional `$conditions` parameter to the `innerJoin`, `leftJoin` and `rightJoin` methods 
of the `Query` class, whose values are bound as parameters (an empty array matches no rows)
- **NOTE:** Classes which extend `Query` and override the `innerJoin`, `leftJoin` or `rightJoin` methods 
must add the `array $conditions = []` parameter to their method signature
- Added support for arrays with the `in` and `!in` operators, and booleans with the `null` and `!null` operators
- Added support for table aliases (`table alias` or `table AS alias`) to the `Query` class. 
In strict mode, aliases defined in `select` can be used in `orderBy`
- Added optional `charset` configuration to the `MySql` adapter
- Added support for custom adapters to `DbFactory`, using their fully qualified class name
- Added PHPUnit tests (including MySQL integration tests), PHPStan and a GitHub Actions workflow, 
which tests PHP 8.0 to 8.5 with MySQL 8.0 and 8.4

### Changed

- `Query::select()` with no columns now selects all columns, instead of building an invalid query
- Named parameters used by `Db` can now be given with or without a leading `:`
- `Db::getLastParameters()` now returns the parameters of the last query for all methods 
(previously only `query`, `select`, `row` and `single`)
- `Query::getLastParameters()` now includes the parameters of join conditions
- `Query` exception messages which include identifiers or values are now shortened, 
with characters which could be used for markup replaced
- `Query` now releases each statement once its result has been fetched
- `Query` now skips formatting the result when no JSON keys are selected
- `Query::where()` and `Query::orWhere()` now throw `QueryException` for values which cannot be used with the operator 
(`null` with the starts with, ends with, has, `in` and `!in` operators, arrays with operators other than `in` and `!in`, 
and objects which are not `Stringable`), which previously threw a `TypeError`
- The `null` and `!null` operators of `Query` now accept booleans, which previously threw `QueryException` for `false`
- `Db` now tracks a count and total duration per connection instead of storing every query duration, 
so memory usage no longer grows with the number of queries

### Deprecated

- Deprecated the detection of MySQL functions in `Query::where()` values; use `Query::raw()` instead
- Deprecated `Db::getLastQuery()` and `Query::getLastQuery()`; use `toSql()` instead
- Deprecated `Db::getLastParameters()` and `Query::getLastParameters()`; use `getParameters()` instead
- Deprecated `Db::setQueryTime()`; use `Db::table()` instead

### Fixed

- Fixed `Db::getQueryTime()` returning a formatted string
- Fixed destructing one `Db` instance disconnecting the database connections shared with other instances. 
Connections are now disconnected once no instances remain
- Fixed `Db::getLastQuery()` treating `$` and `\` in parameter values as backreferences, replacing placeholders 
within previously inserted values, and removing trailing characters of the last condition's value
- Fixed `Db::getLastQuery()` triggering a deprecation notice for `null` parameter values
- Fixed `Query::startGroup()` generating invalid SQL when starting a group as the first item of another group
- Fixed `Query` generating invalid SQL for JSON keys (`COLUMN->KEY`) in `where` and `orderBy` 
when the column did not include the table name
- Fixed `Query` generating invalid SQL when using a table alias
- Fixed stray space in the port of the `MySql` adapter DSN

### Security

- `Query::where()` and `Query::orWhere()` now only inject a value into the query as a MySQL function when 
the entire value is a single call to a supported function, whose arguments consist only of nested calls 
to supported functions, column names, numbers, simple quoted strings and keywords. 
Previously, any value which started with a supported function name (such as `LOWER('a') OR 1=1`) was injected, 
allowing SQL injection when values came from user input. Other values are now bound as parameters. 
Use `Query::raw()` for other expressions, or strict mode to disable function detection entirely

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