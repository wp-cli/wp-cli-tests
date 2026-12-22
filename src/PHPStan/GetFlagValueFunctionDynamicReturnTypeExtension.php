<?php

/**
 * Set return type of \WP_CLI\Utils\get_flag_value().
 */

declare(strict_types=1);

namespace WP_CLI\Tests\PHPStan;

use PhpParser\Node\Expr\FuncCall;
use PHPStan\Analyser\Scope;
use PHPStan\Reflection\FunctionReflection;
use PHPStan\Type\ErrorType;
use PHPStan\Type\NullType;
use PHPStan\Type\Type;
use PHPStan\Type\TypeCombinator;

use function count;

final class GetFlagValueFunctionDynamicReturnTypeExtension implements \PHPStan\Type\DynamicFunctionReturnTypeExtension {

	public function isFunctionSupported( FunctionReflection $functionReflection ): bool {
		return $functionReflection->getName() === 'WP_CLI\Utils\get_flag_value';
	}

	public function getTypeFromFunctionCall(
		FunctionReflection $functionReflection,
		FuncCall $functionCall,
		Scope $scope
	): Type {
		$args = $functionCall->getArgs();

		if ( count( $args ) < 2 ) {
			// Not enough arguments, fall back to the function's declared return type.
			return $functionReflection->getVariants()[0]->getReturnType();
		}

		$assocArgsType = $scope->getType( $args[0]->value );
		$flagArgType   = $scope->getType( $args[1]->value );
		$defaultType   = isset( $args[2] ) ? $scope->getType( $args[2]->value ) : new NullType();

		$hasOffset = $assocArgsType->hasOffsetValueType( $flagArgType );
		if ( $hasOffset->no() ) {
			return $defaultType;
		}

		$valueType = $assocArgsType->getOffsetValueType( $flagArgType );
		if ( $valueType instanceof ErrorType ) {
			return $defaultType;
		}

		// get_flag_value() uses isset(), so a null value also falls back to the default.
		if ( $hasOffset->yes() && $valueType->isNull()->no() ) {
			return $valueType;
		}

		return TypeCombinator::union( TypeCombinator::removeNull( $valueType ), $defaultType );
	}
}
