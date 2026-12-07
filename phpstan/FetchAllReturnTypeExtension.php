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
use PHPStan\Type\DynamicMethodReturnTypeExtension;
use PHPStan\Type\IntegerType;
use PHPStan\Type\MixedType;
use PHPStan\Type\StringType;
use PHPStan\Type\Type;
use PHPStan\Type\TypeCombinator;

/**
 * Narrows the return type of PDOStatement::fetchAll() for PHPStan.
 *
 * With PDO::FETCH_ASSOC, PDO returns a list of rows,
 * each an array keyed by column name.
 * Any other fetch mode keeps the type PHPStan infers.
 */
final class FetchAllReturnTypeExtension implements DynamicMethodReturnTypeExtension
{

    public function getClass(): string
    {
        return PDOStatement::class;
    }

    public function isMethodSupported(MethodReflection $methodReflection): bool
    {
        return $methodReflection->getName() === 'fetchAll';
    }

    public function getTypeFromMethodCall(MethodReflection $methodReflection, MethodCall $methodCall, Scope $scope): ?Type
    {

        $args = $methodCall->getArgs();

        if (!isset($args[0]) || $scope->getType($args[0]->value)->getConstantScalarValues() !== [PDO::FETCH_ASSOC]) {
            return null;
        }

        $row = new ArrayType(new StringType(), new MixedType());

        return TypeCombinator::intersect(new ArrayType(new IntegerType(), $row), new AccessoryArrayListType());

    }

}
