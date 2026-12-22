<?php

/**
 * Test data for WpParseUrlFunctionDynamicReturnTypeExtension.
 */

declare(strict_types=1);

namespace WP_CLI\Tests\Tests\PHPStan;

use function WP_CLI\Utils\get_flag_value;
use function PHPStan\Testing\assertType;

$value = get_flag_value(
	[
		'foo' => 'bar',
		'baz' => 'qux',
	],
	'foo'
);
assertType( "'bar'", $value );

$value = get_flag_value(
	[
		'foo' => 'bar',
		'baz' => 'qux',
	],
	'bar'
);
assertType( 'null', $value );

$value = get_flag_value(
	[
		'foo' => 'bar',
		'baz' => 'qux',
	],
	'bar',
	123
);
assertType( '123', $value );

$value = get_flag_value(
	[
		'foo' => 'bar',
		'baz' => true,
	],
	'baz',
	123
);
assertType( 'true', $value );

$assoc_args = [
	'foo' => 'bar',
	'baz' => true,
];
$key        = 'baz';

$value = get_flag_value( $assoc_args, $key, 123 );
assertType( 'true', $value );

$value = get_flag_value( $assoc_args, $key2, 123 );
assertType( "123|'bar'|true", $value );

/**
 * @param array{foo?: string, bar?: 'json'|'xml', baz: bool, qux: string|null} $assoc_args
 */
function test_shape_with_optional_keys( array $assoc_args ): void {
	assertType( 'string|null', get_flag_value( $assoc_args, 'foo' ) );
	assertType( "'json'|'xml'|null", get_flag_value( $assoc_args, 'bar' ) );
	assertType( "'json'|'xml'|false", get_flag_value( $assoc_args, 'bar', false ) );
	assertType( 'bool', get_flag_value( $assoc_args, 'baz', 123 ) );
	assertType( '123|string', get_flag_value( $assoc_args, 'qux', 123 ) );
}

/**
 * @param array<string, string>           $string_args
 * @param array{foo: null}                $null_args
 * @param array{foo: 'a'}|array{bar: 'b'} $union_args
 */
function test_general_and_merged_arrays( array $string_args, array $null_args, array $union_args, array $untyped_args, string $dynamic_key ): void {
	$merged = array_merge( [ 'count' => 100 ], $untyped_args );
	assertType( 'mixed', get_flag_value( $merged, 'format', 'progress' ) );

	assertType( 'string|null', get_flag_value( $string_args, 'format' ) );
	assertType( 'string|false', get_flag_value( $string_args, $dynamic_key, false ) );
	assertType( '123', get_flag_value( $null_args, 'foo', 123 ) );
	assertType( '123', get_flag_value( [], $dynamic_key, 123 ) );
	assertType( "'a'|null", get_flag_value( $union_args, 'foo' ) );
}
