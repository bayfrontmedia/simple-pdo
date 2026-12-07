<?php

declare(strict_types=1);

namespace Bayfront\SimplePdo\PHPStan;

use PDO;
use PDOStatement;
use PhpParser\Node\Expr\MethodCall;
use PHPStan\Analyser\Scope;
use PHPStan\Reflection\MethodReflection;
use PHPStan\Type\Accessory\AccessoryArrayListType;
use PHPStan\Type\ArrayType;
use PHPStan\Type\Constant\ConstantBooleanType;
use PHPStan\Type\DynamicMethodReturnTypeExtension;
use PHPStan\Type\FloatType;
use PHPStan\Type\IntegerType;
use PHPStan\Type\MixedType;
use PHPStan\Type\NullType;
use PHPStan\Type\ObjectType;
use PHPStan\Type\StringType;
use PHPStan\Type\Type;
use PHPStan\Type\TypeCombinator;
use stdClass;

/**
 * Corrects the return types of PDOStatement methods for PHPStan.
 *
 * - fetch() and fetchAll() with PDO::FETCH_ASSOC return rows as arrays keyed by column name,
 *   and with PDO::FETCH_OBJ as stdClass objects. fetchAll() returns a list of rows.
 *   Any other fetch mode keeps the type PHPStan infers.
 * - fetchColumn() can return a float, as PDO returns native types as of PHP 8.1.
 */
final class PdoStatementReturnTypeExtension implements DynamicMethodReturnTypeExtension
{

    public function getClass(): string
    {
        return PDOStatement::class;
    }

    public function isMethodSupported(MethodReflection $methodReflection): bool
    {
        return in_array($methodReflection->getName(), ['fetch', 'fetchAll', 'fetchColumn'], true);
    }

    public function getTypeFromMethodCall(MethodReflection $methodReflection, MethodCall $methodCall, Scope $scope): ?Type
    {

        if ($methodReflection->getName() === 'fetchColumn') {
            return TypeCombinator::union(new IntegerType(), new FloatType(), new StringType(), new NullType(), new ConstantBooleanType(false));
        }

        $row = $this->getRowType($methodCall, $scope);

        if ($row === null) {
            return null;
        }

        if ($methodReflection->getName() === 'fetch') {
            return TypeCombinator::union($row, new ConstantBooleanType(false));
        }

        return TypeCombinator::intersect(new ArrayType(new IntegerType(), $row), new AccessoryArrayListType());

    }

    /**
     * Returns the type of a row for the fetch mode(s) of a method call, or null if any mode is not supported.
     *
     * @param MethodCall $methodCall
     * @param Scope $scope
     * @return Type|null
     */
    private function getRowType(MethodCall $methodCall, Scope $scope): ?Type
    {

        $args = $methodCall->getArgs();

        if (!isset($args[0])) {
            return null;
        }

        $modes = $scope->getType($args[0]->value)->getConstantScalarValues();

        if (empty($modes)) {
            return null;
        }

        $types = [];

        foreach ($modes as $mode) {

            $type = match ($mode) {
                PDO::FETCH_ASSOC => new ArrayType(new StringType(), new MixedType()),
                PDO::FETCH_OBJ => new ObjectType(stdClass::class),
                default => null
            };

            if ($type === null) {
                return null;
            }

            $types[] = $type;

        }

        return TypeCombinator::union(...$types);

    }

}
