<?php

declare(strict_types=1);

namespace Bayfront\SimplePdo;

/**
 * Aggregate functions which can be used with Query::aggregate().
 */
enum Aggregate: string
{

    case AVG = 'AVG';
    case AVG_DISTINCT = 'AVG_DISTINCT';
    case COUNT = 'COUNT';
    case COUNT_DISTINCT = 'COUNT_DISTINCT';
    case MAX = 'MAX';
    case MIN = 'MIN';
    case SUM = 'SUM';
    case SUM_DISTINCT = 'SUM_DISTINCT';

    /**
     * Returns the SQL for this aggregate function of a given (quoted) column.
     *
     * @param string $column
     * @return string
     */
    public function toSql(string $column): string
    {
        return match ($this) {
            self::AVG => 'AVG(' . $column . ')',
            self::AVG_DISTINCT => 'AVG(DISTINCT ' . $column . ')',
            self::COUNT => 'COUNT(' . $column . ')',
            self::COUNT_DISTINCT => 'COUNT(DISTINCT ' . $column . ')',
            self::MAX => 'MAX(' . $column . ')',
            self::MIN => 'MIN(' . $column . ')',
            self::SUM => 'SUM(' . $column . ')',
            self::SUM_DISTINCT => 'SUM(DISTINCT ' . $column . ')'
        };
    }

}
