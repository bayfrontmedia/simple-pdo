<?php

declare(strict_types=1);

namespace Bayfront\SimplePdo\Tests;

use PDO;
use PDOException;
use PDOStatement;

/**
 * A statement which fails while its result is fetched, used to test that the error is wrapped
 * and the statement is released.
 */
final class FailingFetchStatement extends PDOStatement
{

    public static int $closed = 0; // Number of statements released

    private function __construct()
    {
    }

    public function fetch(int $mode = PDO::FETCH_DEFAULT, int $cursorOrientation = PDO::FETCH_ORI_NEXT, int $cursorOffset = 0): mixed
    {
        throw new PDOException('Fetch failed');
    }

    public function fetchAll(int $mode = PDO::FETCH_DEFAULT, mixed ...$args): array
    {
        throw new PDOException('Fetch failed');
    }

    public function fetchColumn(int $column = 0): mixed
    {
        throw new PDOException('Fetch failed');
    }

    public function closeCursor(): bool
    {
        self::$closed++;
        return parent::closeCursor();
    }

}
