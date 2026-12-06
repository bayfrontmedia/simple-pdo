<?php

declare(strict_types=1);

namespace Bayfront\SimplePdo;

use Stringable;

/**
 * A raw SQL expression which will be injected into a query as-is.
 *
 * Never create this from user input.
 * See Query::raw().
 */
final readonly class Raw implements Stringable
{

    public function __construct(public string $sql)
    {
    }

    public function __toString(): string
    {
        return $this->sql;
    }

}
