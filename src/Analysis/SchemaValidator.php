<?php
/**
 * Minimal JSON Schema (2020-12 subset) validator for the audit response schema.
 * Supports: type (incl. arrays of types), enum, required, properties,
 * additionalProperties:false, items, maxItems, maxLength, minimum, maximum, $ref (#/$defs/...).
 *
 * Decoded JSON objects must be passed as stdClass (json_decode without assoc)
 * so that {} and [] stay distinguishable.
 *
 * @package GeoInspector
 */

namespace GeoInspector\Analysis;

defined( 'ABSPATH' ) || exit;

final class SchemaValidator {

	/** @var string[] */
	private array $errors = array();

	public function __construct( private \stdClass $root ) {}

	public static function from_file( string $file ): self {
		$schema = json_decode( (string) file_get_contents( $file ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		if ( ! $schema instanceof \stdClass ) {
			throw new \RuntimeException( 'Invalid schema file.' );
		}
		return new self( $schema );
	}

	/** @return string[] Errors; empty when valid. */
	public function validate( mixed $data ): array {
		$this->errors = array();
		$this->check( $data, $this->root, '$' );
		return $this->errors;
	}

	/** Schema as an associative array, for sending to providers. */
	public function schema_array(): array {
		return json_decode( (string) wp_json_encode( $this->root ), true );
	}

	private function check( mixed $value, \stdClass $schema, string $path ): void {
		if ( count( $this->errors ) >= 25 ) {
			return;
		}
		if ( isset( $schema->{'$ref'} ) ) {
			$schema = $this->resolve( (string) $schema->{'$ref'} );
		}
		if ( isset( $schema->type ) ) {
			$types = (array) $schema->type;
			$ok    = false;
			foreach ( $types as $t ) {
				if ( $this->is_type( $value, (string) $t ) ) {
					$ok = true;
					break;
				}
			}
			if ( ! $ok ) {
				$this->errors[] = "{$path}: expected " . implode( '|', $types );
				return;
			}
		}
		if ( isset( $schema->enum ) && ! in_array( $value, (array) $schema->enum, true ) ) {
			$this->errors[] = "{$path}: not an allowed value";
		}
		if ( is_string( $value ) && isset( $schema->maxLength ) && mb_strlen( $value ) > (int) $schema->maxLength ) {
			$this->errors[] = "{$path}: longer than {$schema->maxLength}";
		}
		if ( ( is_int( $value ) || is_float( $value ) ) ) {
			if ( isset( $schema->minimum ) && $value < $schema->minimum ) {
				$this->errors[] = "{$path}: below minimum";
			}
			if ( isset( $schema->maximum ) && $value > $schema->maximum ) {
				$this->errors[] = "{$path}: above maximum";
			}
		}
		if ( is_array( $value ) ) {
			if ( isset( $schema->maxItems ) && count( $value ) > (int) $schema->maxItems ) {
				$this->errors[] = "{$path}: more than {$schema->maxItems} items";
			}
			if ( isset( $schema->items ) && $schema->items instanceof \stdClass ) {
				foreach ( $value as $i => $item ) {
					$this->check( $item, $schema->items, "{$path}[{$i}]" );
				}
			}
		}
		if ( $value instanceof \stdClass ) {
			$props = isset( $schema->properties ) ? (array) $schema->properties : array();
			foreach ( (array) ( $schema->required ?? array() ) as $req ) {
				if ( ! property_exists( $value, $req ) ) {
					$this->errors[] = "{$path}.{$req}: required";
				}
			}
			foreach ( get_object_vars( $value ) as $k => $v ) {
				if ( isset( $props[ $k ] ) ) {
					$this->check( $v, $props[ $k ], "{$path}.{$k}" );
				} elseif ( isset( $schema->additionalProperties ) && false === $schema->additionalProperties ) {
					$this->errors[] = "{$path}.{$k}: unexpected property";
				}
			}
		}
	}

	private function is_type( mixed $v, string $type ): bool {
		return match ( $type ) {
			'object'  => $v instanceof \stdClass,
			'array'   => is_array( $v ) && array_is_list( $v ),
			'string'  => is_string( $v ),
			'integer' => is_int( $v ) || ( is_float( $v ) && floor( $v ) === $v && abs( $v ) < PHP_INT_MAX ),
			'number'  => is_int( $v ) || is_float( $v ),
			'boolean' => is_bool( $v ),
			'null'    => null === $v,
			default   => false,
		};
	}

	private function resolve( string $ref ): \stdClass {
		if ( ! str_starts_with( $ref, '#/' ) ) {
			throw new \RuntimeException( 'Only local $ref supported.' );
		}
		$node = $this->root;
		foreach ( explode( '/', substr( $ref, 2 ) ) as $seg ) {
			$node = $node->{$seg} ?? null;
			if ( ! $node instanceof \stdClass ) {
				throw new \RuntimeException( 'Unresolvable $ref ' . esc_html( (string) $ref ) );
			}
		}
		return $node;
	}
}
