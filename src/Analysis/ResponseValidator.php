<?php
/**
 * Validates model output against the schema AND against the snapshot:
 * block IDs must exist, evidence excerpts must actually appear in the cited
 * block. Unverifiable evidence is kept but flagged, never shown as verified.
 *
 * @package GeoInspector
 */

namespace GeoInspector\Analysis;

defined( 'ABSPATH' ) || exit;

final class ResponseValidator {

	public const MAX_BYTES = 200000;

	public function __construct( private SchemaValidator $schema ) {}

	/**
	 * Parse raw model text into a decoded object. Accepts a bare JSON object, or
	 * one wrapped in a single ```json fence (common for non-strict models).
	 *
	 * @return \stdClass|string Decoded object, or an error string.
	 */
	public function parse( string $raw ): \stdClass|string {
		if ( strlen( $raw ) > self::MAX_BYTES ) {
			return 'Response exceeds size limit.';
		}
		$raw = trim( $raw );
		if ( preg_match( '/^```(?:json)?\s*\n(.*)\n```$/s', $raw, $m ) ) {
			$raw = trim( $m[1] );
		}
		if ( '' === $raw || '{' !== $raw[0] ) {
			return 'Response is not a JSON object.';
		}
		try {
			$data = json_decode( $raw, false, 32, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING );
		} catch ( \JsonException $e ) {
			return 'Malformed JSON: ' . $e->getMessage();
		}
		return $data instanceof \stdClass ? $data : 'Response is not a JSON object.';
	}

	/**
	 * @param \stdClass                      $data     Parsed model output.
	 * @param array<int,array<string,mixed>> $records  Snapshot records.
	 * @return array{ok:bool,errors:string[],result?:array<string,mixed>}
	 */
	public function validate( \stdClass $data, array $records ): array {
		$errors = $this->schema->validate( $data );
		if ( $errors ) {
			return array( 'ok' => false, 'errors' => $errors );
		}

		$by_id = array();
		foreach ( $records as $r ) {
			$by_id[ $r['id'] ] = $r;
		}

		$categories = array();
		$dropped    = 0;
		foreach ( get_object_vars( $data->categories ) as $key => $cat ) {
			$valid_ids = array_values( array_filter( $cat->block_ids, static fn( $id ) => isset( $by_id[ $id ] ) ) );
			$dropped  += count( $cat->block_ids ) - count( $valid_ids );
			$categories[ $key ] = array(
				'score'     => null === $cat->score ? null : (int) $cat->score,
				'rationale' => $cat->rationale,
				'block_ids' => $valid_ids,
			);
		}

		$findings = array();
		foreach ( $data->findings as $f ) {
			$block_id = $f->block_id;
			$status   = 'none';           // no excerpt given (article-wide finding)
			if ( null !== $block_id && ! isset( $by_id[ $block_id ] ) ) {
				$status   = 'invalid_block';
				$block_id = null;
			} elseif ( '' !== trim( $f->evidence ) ) {
				$status = $this->evidence_matches( $f->evidence, $block_id ? array( $by_id[ $block_id ] ) : $records )
					? 'verified'
					: 'unverified';
			}
			$findings[] = array(
				'category'        => $f->category,
				'severity'        => $f->severity,
				'block_id'        => $block_id,
				'evidence'        => $f->evidence,
				'evidence_status' => $status,
				'problem'         => $f->problem,
				'recommendation'  => $f->recommendation,
			);
		}

		$rank = array( 'high' => 0, 'medium' => 1, 'low' => 2 );
		usort( $findings, static fn( $a, $b ) => $rank[ $a['severity'] ] <=> $rank[ $b['severity'] ] );

		return array(
			'ok'     => true,
			'errors' => array(),
			'result' => array(
				'categories'        => $categories,
				'findings'          => $findings,
				'missing_questions' => $data->missing_questions,
				'limitations'       => $data->limitations,
				'dropped_block_ids' => $dropped,
			),
		);
	}

	/** @param array<int,array<string,mixed>> $records */
	private function evidence_matches( string $evidence, array $records ): bool {
		$needle = self::normalize_for_match( $evidence );
		if ( '' === $needle ) {
			return false;
		}
		// "A ... B" = elided quote: every fragment must appear verbatim, in order,
		// within one block. Tiny fragments ("the") are too weak to count as evidence.
		$parts = array_values( array_filter( array_map( 'trim', explode( '...', $needle ) ), static fn( $p ) => '' !== $p ) );
		if ( count( $parts ) > 1 && min( array_map( 'mb_strlen', $parts ) ) < 8 ) {
			return false;
		}
		foreach ( $records as $r ) {
			$hay = self::normalize_for_match( (string) $r['text'] );
			$pos = 0;
			foreach ( $parts as $part ) {
				$found = mb_strpos( $hay, $part, $pos );
				if ( false === $found ) {
					continue 2;
				}
				$pos = $found + mb_strlen( $part );
			}
			return true;
		}
		return false;
	}

	/**
	 * Canonical form used on BOTH the excerpt and the block text before the
	 * substring check. Models often "tidy" quotes, dashes, spacing or add an
	 * ellipsis, so a byte-exact comparison rejects honest excerpts, while an
	 * over-lenient one would mark paraphrases as verified.
	 */
	public static function normalize_for_match( string $text ): string {
		// Typography-only folding: word choice and order must still match,
		// so paraphrases stay "unverified".
		if ( class_exists( '\Normalizer' ) ) {
			$text = (string) \Normalizer::normalize( $text, \Normalizer::FORM_KC ); // also turns … into ...
		}
		$text = strtr(
			$text,
			array(
				'‘' => "'", '’' => "'", '‚' => "'", '′' => "'",
				'“' => '"', '”' => '"', '„' => '"', '«' => '"', '»' => '"', '″' => '"',
				'–' => '-', '—' => '-', '‐' => '-', '‑' => '-', '−' => '-',
				"\u{00AD}" => '', "\u{200B}" => '', "\u{FEFF}" => '',
			)
		);
		$text = mb_strtolower( $text, 'UTF-8' );
		$text = (string) preg_replace( '/\s+/u', ' ', $text );
		// Models trim quotes with ellipses or wrap them in quote marks.
		$text = (string) preg_replace( '/^(?:\.{3}|["\'\s])+|(?:\.{3}|["\'\s])+$/u', '', $text );
		return trim( $text );
	}
}
