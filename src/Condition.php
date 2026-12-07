<?php

declare(strict_types=1);

namespace Bayfront\SimplePdo;

/**
 * Conditions used to join clauses, such as with Query::startGroup().
 */
enum Condition: string
{

    case AND = 'AND';
    case OR = 'OR';

}
