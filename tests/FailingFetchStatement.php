<?php

declare(strict_types=1);

namespace Bayfront\SimplePdo\Tests;

use PDO;
use PDOException;
use PDOStatement;

/**
 * A statement which fails while its result is fetched, used to test that the error is wrapped.
 */
final class FailingFetchStatement extends PDOStatement
{

    private function __construct()
    {
    }

    public function fetchAll(int $mode = PDO::FETCH_DEFAULT, mixed ...$args): array
    {
        throw new PDOException('Fetch failed');
    }

}
