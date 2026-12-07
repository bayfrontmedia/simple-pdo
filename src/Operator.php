<?php

declare(strict_types=1);

namespace Bayfront\SimplePdo;

/**
 * Operators which can be used with Query::where() and Query::orWhere().
 */
enum Operator: string
{

    case EQUALS = 'eq';
    case DOES_NOT_EQUAL = '!eq';
    case LESS_THAN = 'lt';
    case GREATER_THAN = 'gt';
    case LESS_THAN_OR_EQUAL = 'le';
    case GREATER_THAN_OR_EQUAL = 'ge';
    case STARTS_WITH = 'sw';
    case DOES_NOT_START_WITH = '!sw';
    case STARTS_WITH_INSENSITIVE = 'isw';
    case DOES_NOT_START_WITH_INSENSITIVE = '!isw';
    case ENDS_WITH = 'ew';
    case DOES_NOT_END_WITH = '!ew';
    case ENDS_WITH_INSENSITIVE = 'iew';
    case DOES_NOT_END_WITH_INSENSITIVE = '!iew';
    case HAS = 'has';
    case DOES_NOT_HAVE = '!has';
    case HAS_INSENSITIVE = 'ihas';
    case DOES_NOT_HAVE_INSENSITIVE = '!ihas';
    case IN = 'in';
    case NOT_IN = '!in';
    case NULL = 'null';
    case NOT_NULL = '!null';

    /**
     * Returns the SQL comparison operator, or null if this is not a comparison operator.
     *
     * @return string|null
     */
    public function comparison(): ?string
    {
        return match ($this) {
            self::EQUALS => '=',
            self::DOES_NOT_EQUAL => '!=',
            self::LESS_THAN => '<',
            self::GREATER_THAN => '>',
            self::LESS_THAN_OR_EQUAL => '<=',
            self::GREATER_THAN_OR_EQUAL => '>=',
            default => null
        };
    }

    /**
     * Returns the LIKE definition as [negated, case-sensitive, value prefix, value suffix],
     * or null if this is not a LIKE operator.
     *
     * @return array{bool, bool, string, string}|null
     */
    public function like(): ?array
    {
        return match ($this) {
            self::STARTS_WITH => [false, true, '', '%'],
            self::DOES_NOT_START_WITH => [true, true, '', '%'],
            self::STARTS_WITH_INSENSITIVE => [false, false, '', '%'],
            self::DOES_NOT_START_WITH_INSENSITIVE => [true, false, '', '%'],
            self::ENDS_WITH => [false, true, '%', ''],
            self::DOES_NOT_END_WITH => [true, true, '%', ''],
            self::ENDS_WITH_INSENSITIVE => [false, false, '%', ''],
            self::DOES_NOT_END_WITH_INSENSITIVE => [true, false, '%', ''],
            self::HAS => [false, true, '%', '%'],
            self::DOES_NOT_HAVE => [true, true, '%', '%'],
            self::HAS_INSENSITIVE => [false, false, '%', '%'],
            self::DOES_NOT_HAVE_INSENSITIVE => [true, false, '%', '%'],
            default => null
        };
    }

}
