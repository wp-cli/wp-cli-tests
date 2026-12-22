<?php

/**
 * Test data for GetFlagValueFunctionDynamicReturnTypeExtension with unsealed array shapes (PHPStan 2.x).
 */

declare(strict_types=1);

namespace WP_CLI\Tests\Tests\PHPStan;

use function WP_CLI\Utils\get_flag_value;
use function PHPStan\Testing\assertType;

/**
 * @param array{count: int, ...}                 $assoc_args
 * @param array{count: int, ...<string, string>} $typed_unsealed
 */
function test_unsealed_array_shapes( array $assoc_args, array $typed_unsealed ): void {
	assertType( 'int', get_flag_value( $assoc_args, 'count', 10 ) );
	assertType( 'mixed', get_flag_value( $assoc_args, 'format' ) );
	assertType( 'mixed', get_flag_value( $assoc_args, 'format', 'progress' ) );

	assertType( 'int', get_flag_value( $typed_unsealed, 'count', 10 ) );
	assertType( 'string|null', get_flag_value( $typed_unsealed, 'format' ) );
	assertType( 'string|false', get_flag_value( $typed_unsealed, 'format', false ) );
}
