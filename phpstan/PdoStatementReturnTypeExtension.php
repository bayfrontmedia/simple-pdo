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
use PHPStan\Type\ConstantTypeHelper;
use PHPStan\Type\DynamicMethodReturnTypeExtension;
use PHPStan\Type\FloatType;
use PHPStan\Type\IntegerType;
use PHPStan\Type\MixedType;
use PHPStan\Type\NullType;
use PHPStan\Type\StringType;
use PHPStan\Type\Type;
use PHPStan\Type\TypeCombinator;

/**
 * Corrects the return types of PDOStatement methods for PHPStan.
 *
 * - fetchAll() with PDO::FETCH_ASSOC returns a list of rows, each an array keyed by column name.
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
        return in_array($methodReflection->getName(), ['fetchAll', 'fetchColumn'], true);
    }

    public function getTypeFromMethodCall(MethodReflection $methodReflection, MethodCall $methodCall, Scope $scope): ?Type
    {

        if ($methodReflection->getName() === 'fetchColumn') {
            return TypeCombinator::union(new IntegerType(), new FloatType(), new StringType(), new NullType(), ConstantTypeHelper::getTypeFromValue(false));
        }

        $args = $methodCall->getArgs();

        if (!isset($args[0]) || $scope->getType($args[0]->value)->getConstantScalarValues() !== [PDO::FETCH_ASSOC]) {
            return null;
        }

        $row = new ArrayType(new StringType(), new MixedType());

        return TypeCombinator::intersect(new ArrayType(new IntegerType(), $row), new AccessoryArrayListType());

    }

}
