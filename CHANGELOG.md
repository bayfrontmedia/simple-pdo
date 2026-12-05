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

## [6.0.0] - Upcoming

### Added

- Added `Raw` class and `Query::raw()` method to explicitly opt in to raw SQL expressions (e.g. MySQL functions) in `select`, `where`, `groupBy` and `orderBy`
- Added `Identifier` class to validate and quote table and column names
- Added `reset` and `cursor` methods to `Query` class
- Added support for table aliases and `AS` aliases (validated and quoted) to the `Query` class
- Added support for arrays with the `in` and `!in` operators, and booleans with the `null` and `!null` operators
- Added optional `charset` configuration to `MySql` adapter (default: `utf8mb4`)
- Added optional `$conditions` parameter to the `innerJoin`, `leftJoin` and `rightJoin` methods of the `Query` class, whose values are bound as parameters
- Added support for starting a group as the first item of another group with `Query::startGroup()`
- Added PHPUnit tests

### Changed

- **Breaking:** Minimum PHP version is now `8.4`
- **Breaking:** Removed the `bayfrontmedia/php-array-helpers` dependency
- **Breaking:** Table and column names used by `Db` and `Query` must be valid identifiers, are backtick-quoted, and throw `QueryException` otherwise. Functions and expressions in column positions must now use `Query::raw()`
- **Breaking:** Values passed to `Query::where()` are always bound as parameters. Strings which look like MySQL functions are no longer injected into the query; use `Query::raw()` instead
- **Breaking:** `Db` connections are now stored per instance, instead of being shared (and disconnected) between all instances
- **Breaking:** `Db` and `Query` now set `PDO::ATTR_ERRMODE` to `PDO::ERRMODE_EXCEPTION` on every `PDO` instance they use
- `Db::getLastQuery()` and `Query::getLastQuery()` accept `bool $include_parameters = false` to return the last query with properly quoted parameters inserted, for debugging only
- **Breaking:** `Db::update()` with no conditions now updates all rows, instead of generating an invalid query
- **Breaking:** The starts with, ends with and has operators of `Query` now match `%` and `_` in values literally
- **Breaking:** `Query::where()` with `eq`/`!eq` and a `null` value now uses `IS NULL`/`IS NOT NULL`
- **Breaking:** `Query` joins are now added in the order they are defined
- **Breaking:** `Query::aggregate()` no longer uses `ORDER BY`, and throws `QueryException` for an invalid aggregate
- **Breaking:** `MySql` adapter now uses `utf8mb4`, disables emulated prepared statements, defaults to `PDO::FETCH_ASSOC`, and rejects `;` in DSN values
- **Breaking:** `UnableToConnectException` now has a generic message; the original exception is available using `getPrevious()`
- `Query::select()` with no columns now selects all columns
- `Db` now uses a single method to execute queries, build conditions and record query durations (including failed queries)
- `Db` now tracks a count and total duration per connection, instead of storing every duration
- `Db` and `Query` now use `hrtime`, typed properties and strict types
- `Query` operators now use lookup tables, and the JSON result formatting is skipped when no JSON keys are selected
- `DbFactory` now only accepts adapters which implement `AdapterInterface`
- `Db::getQueryTime()` now returns a rounded float

### Removed

- **Breaking:** Removed deprecated `Query::getTotalRows()`; use `Query::aggregate()` instead

### Fixed

- Fixed `Db::getQueryTime()` returning a formatted string
- Fixed `Db::getLastQuery()` corrupting values containing `$1`, `\1`, or placeholders with a shared prefix
- Fixed `rtrim` character-set bug when building conditions
- Fixed table prefix preventing JSON keys from being parsed in `Query` conditions

### Security

- Fixed SQL injection via table/column names and function-looking values in `Db` and `Query`
- Fixed possible DSN option injection in `MySql` adapter
- Fixed possible loading of arbitrary classes by `DbFactory`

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