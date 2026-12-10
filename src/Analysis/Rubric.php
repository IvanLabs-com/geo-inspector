<?php
/**
 * Versioned scoring rubric loaded from resources/rubrics/*.json.
 *
 * @package GeoInspector
 */

namespace GeoInspector\Analysis;

defined( 'ABSPATH' ) || exit;

final class Rubric {

	/**
	 * @param array<string,array{key:string,label:string,weight:int,focus:string}> $categories keyed by key
	 * @param array<string,string>                                                 $anchors
	 */
	private function __construct(
		public readonly string $version,
		public readonly int $coverage_threshold,
		public readonly array $categories,
		public readonly array $anchors,
	) {}

	public static function load( string $file ): self {
		$data = json_decode( (string) file_get_contents( $file ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local file.
		if ( ! is_array( $data ) || empty( $data['categories'] ) ) {
			throw new \RuntimeException( 'Invalid rubric file: ' . esc_html( basename( $file ) ) );
		}
		$cats = array();
		foreach ( $data['categories'] as $c ) {
			$cats[ $c['key'] ] = array(
				'key'    => (string) $c['key'],
				'label'  => (string) $c['label'],
				'weight' => (int) $c['weight'],
				'focus'  => (string) $c['focus'],
			);
		}
		if ( 100 !== array_sum( array_column( $cats, 'weight' ) ) ) {
			throw new \RuntimeException( 'Rubric weights must sum to 100.' );
		}
		return new self( (string) $data['version'], (int) $data['coverage_threshold'], $cats, (array) $data['anchors'] );
	}

	/** @return string[] */
	public function keys(): array {
		return array_keys( $this->categories );
	}

	/** Shape sent to the model: no weights (the model must not reason about the aggregate). */
	public function for_prompt(): array {
		return array(
			'version'    => $this->version,
			'anchors'    => $this->anchors,
			'categories' => array_values(
				array_map(
					static fn( $c ) => array( 'key' => $c['key'], 'label' => $c['label'], 'focus' => $c['focus'] ),
					$this->categories
				)
			),
		);
	}
}
