## Simple PDO

A simple and secure database abstraction layer which utilizes the PDO interface and supports working 
with multiple databases.

Simple PDO was designed to provide a collection of functions which ensure safe and secure database queries 
with a simple-to-use interface without compromising speed - all the while supporting simultaneous connections 
of multiple databases.

Simple PDO also utilizes prepared statements using named bindings to protect against SQL injections.

- [License](#license)
- [Author](#author)
- [Requirements](#requirements)
- [Installation](#installation)
- [Tests](#tests)
- [Documentation](#documentation)

## License

This project is open source and available under the [MIT License](LICENSE).

## Author

<img src="https://cdn1.onbayfront.com/bfm/brand/bfm-logo.svg" alt="Bayfront Media" width="250" />

- [Bayfront Media homepage](https://www.bayfrontmedia.com?utm_source=github&amp;utm_medium=direct)
- [Bayfront Media GitHub](https://github.com/bayfrontmedia)

## Requirements

* PHP `^8.0` (Tested up to `8.5`)
* PDO PHP extension

## Installation

```
composer require bayfrontmedia/simple-pdo
```

## Tests

```shell
composer install
composer test
composer analyse
```

MySQL integration tests are skipped unless the `SIMPLE_PDO_MYSQL_HOST`, `SIMPLE_PDO_MYSQL_PORT`, 
`SIMPLE_PDO_MYSQL_DATABASE`, `SIMPLE_PDO_MYSQL_USER` and `SIMPLE_PDO_MYSQL_PASSWORD` environment variables are defined.

## Documentation

See [documentation](docs/README.md).