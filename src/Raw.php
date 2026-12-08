<?php

namespace Bayfront\SimplePdo;

use Stringable;

/**
 * A raw SQL expression which will be injected into a query as-is.
 *
 * Never create this from user input.
 * See Query::raw().
 */
final class Raw implements Stringable
{

    /**
     * @param string $sql
     */
    public function __construct(public string $sql)
    {
    }

    /**
     * @return string
     */
    public function __toString(): string
    {
        return $this->sql;
    }

}
