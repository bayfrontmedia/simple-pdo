# Documentation: PDO

Simple PDO requires the use of a `PDO` class instance.
It can be created manually, or by using the included adapter.

- [Manual creation](#manual-creation)
- [Using an adapter](#using-an-adapter)

## Manual creation

To create a `PDO` instance manually,
```php
$pdo = new PDO(
    'mysql:host=DB_HOST;dbname=DB_TO_USE',
    'DB_USER',
    'DB_USER_PASSWORD',
    [] // Optional key => value array of driver-specific connection options. 
);
```

## Using an adapter

To create a `PDO` instance, use the adapter's `connect()` static method,
which may throw the following exceptions on failure:

- `Bayfront\SimplePdo\Exceptions\ConfigurationException`- Invalid adapter configuration
- `Bayfront\SimplePdo\Exceptions\UnableToConnectException`- Unable to connect to database

By default, the `MySql` adapter:

- Throws exceptions on errors (`PDO::ATTR_ERRMODE`)
- Disables emulated prepared statements (`PDO::ATTR_EMULATE_PREPARES`)
- Fetches results as associative arrays (`PDO::ATTR_DEFAULT_FETCH_MODE`)
- Returns the number of matched rows from `UPDATE` queries, not only changed rows (`Pdo\Mysql::ATTR_FOUND_ROWS`)
- Rejects queries containing more than one statement (`Pdo\Mysql::ATTR_MULTI_STATEMENTS`)

Any of these can be changed using the `options` array, which overrides the defaults.
Enabling both emulated prepared statements and multiple statements per query is not recommended,
as it weakens the protection against SQL injection.

To connect using TLS, add the `Pdo\Mysql::ATTR_SSL_*` options. For example:

```php
use Pdo\Mysql;

$config = [
    // ...
    'options' => [
        Mysql::ATTR_SSL_CA => '/path/to/ca.pem', // Certificate authority used to verify the server
        Mysql::ATTR_SSL_VERIFY_SERVER_CERT => true,
        // Mysql::ATTR_SSL_CERT => '/path/to/client-cert.pem', // Optional client certificate
        // Mysql::ATTR_SSL_KEY => '/path/to/client-key.pem' // Optional client key
    ]
];
```

The `UnableToConnectException` message is generic to avoid exposing connection details.
The original `PDOException` is available using `getPrevious()`, and should only be logged, never displayed.

```php
use Bayfront\SimplePdo\Adapters\MySql;
use Bayfront\SimplePdo\Exceptions\SimplePdoException;

$config = [
    'host' => 'DB_HOST',
    'port' => 3306,
    'database' => 'DB_TO_USE',
    'user' => 'DB_USER',
    'password' => 'DB_USER_PASSWORD',
    'charset' => 'utf8mb4', // Optional
    'options' => [] // Optional key => value array of PDO connection options
];

try {

    $pdo = MySql::connect($config);

} catch (SimplePdoException $e) {
    echo $e->getMessage();
}
```