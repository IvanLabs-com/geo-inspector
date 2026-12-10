<?php
/**
 * Deterministic structural checks. No network, no API key. These are
 * observations, not a score: they are shown separately from the semantic audit.
 *
 * @package GeoInspector
 */

namespace GeoInspector\Analysis;

defined( 'ABSPATH' ) || exit;

final class LocalAnalyzer {

	public const VERSION = '1';

	/**
	 * @param array<string,mixed> $snapshot From Extractor::snapshot().
	 * @return array{version:string,metrics:array<string,mixed>,checks:array<int,array<string,mixed>>}
	 */
	public function analyze( array $snapshot ): array {
		$records = $snapshot['records'];
		$checks  = array();
		$words   = 0;
		$counts  = array( 'heading' => 0, 'paragraph' => 0, 'list' => 0, 'table' => 0, 'quote' => 0, 'image' => 0, 'caption' => 0, 'code' => 0 );
		$links   = array( 'internal' => 0, 'external' => 0 );
		$domains = array();
		$site    = strtolower( (string) ( $snapshot['meta']['site_host'] ?? '' ) );
		$prev_level      = 1; // the post title acts as H1
		$question_heads  = 0;
		$long_paragraphs = array();

		foreach ( $records as $r ) {
			$counts[ $r['type'] ] = ( $counts[ $r['type'] ] ?? 0 ) + 1;
			$words               += self::word_count( (string) $r['text'] );

			if ( 'heading' === $r['type'] ) {
				$level = (int) ( $r['level'] ?? 2 );
				if ( 1 === $level ) {
					$checks[] = $this->check( 'heading_h1_in_body', 'warning', __( 'The body contains an H1. Themes usually render the post title as H1, so this creates two top-level headings.', 'geo-inspector' ), $r['id'] );
				} elseif ( $level > $prev_level + 1 ) {
					$checks[] = $this->check(
						'heading_skip',
						'notice',
						/* translators: 1: previous heading level, 2: this heading level */
						sprintf( __( 'Heading level jumps from H%1$d to H%2$d. Skipped levels make the outline harder to extract.', 'geo-inspector' ), $prev_level, $level ),
						$r['id']
					);
				}
				$prev_level = $level;
				if ( preg_match( '/\?\s*$/u', (string) $r['text'] ) ) {
					++$question_heads;
				}
				if ( self::word_count( (string) $r['text'] ) > 15 ) {
					$checks[] = $this->check( 'heading_long', 'notice', __( 'Long heading. Short, descriptive headings are easier to use as section labels.', 'geo-inspector' ), $r['id'] );
				}
			}

			if ( 'paragraph' === $r['type'] && self::word_count( (string) $r['text'] ) > 150 ) {
				$long_paragraphs[] = $r['id'];
			}

			if ( 'image' === $r['type'] && empty( $r['has_alt'] ) ) {
				$checks[] = $this->check( 'image_no_alt', 'notice', __( 'Image without alt text. Its content is invisible to text-based extraction.', 'geo-inspector' ), $r['id'] );
			}

			foreach ( $r['links'] as $link ) {
				$host = strtolower( (string) wp_parse_url( $link['href'], PHP_URL_HOST ) );
				if ( '' === $host || $host === $site ) {
					++$links['internal'];
				} else {
					++$links['external'];
					$domains[ $host ] = ( $domains[ $host ] ?? 0 ) + 1;
				}
				if ( preg_match( '/^(click here|here|read more|this|link|more|learn more|ovdje|ovde|klikni)$/iu', trim( $link['text'] ) ) ) {
					$checks[] = $this->check( 'link_vague_text', 'notice', __( 'Vague link text. Descriptive anchor text tells readers and machines what the source is.', 'geo-inspector' ), $r['id'], $link['href'] );
				}
			}
		}

		foreach ( $long_paragraphs as $id ) {
			$checks[] = $this->check( 'paragraph_long', 'notice', __( 'Paragraph over 150 words. Consider splitting so each passage answers one thing.', 'geo-inspector' ), $id );
		}

		$first_para = null;
		foreach ( $records as $r ) {
			if ( 'paragraph' === $r['type'] ) {
				$first_para = $r;
				break;
			}
		}
		if ( $first_para && self::word_count( (string) $first_para['text'] ) > 90 ) {
			$checks[] = $this->check( 'lead_long', 'notice', __( 'The opening paragraph is long. A concise lead that states the main point helps answer extraction.', 'geo-inspector' ), $first_para['id'] );
		}

		if ( $words >= 600 && 0 === $counts['heading'] ) {
			$checks[] = $this->check( 'no_headings', 'warning', __( 'No subheadings in a long article. Sections make individual passages addressable.', 'geo-inspector' ) );
		}
		if ( $words >= 300 && 0 === $links['external'] ) {
			$checks[] = $this->check( 'no_external_links', 'notice', __( 'No outbound links. If the article makes factual claims, linking primary sources makes attribution visible. (This is an observation, not proof of a problem.)', 'geo-inspector' ) );
		}
		if ( '' === trim( (string) $snapshot['meta']['excerpt'] ) ) {
			$checks[] = $this->check( 'no_excerpt', 'info', __( 'No manual excerpt. A one-or-two sentence summary is useful context, but optional.', 'geo-inspector' ) );
		}
		if ( $words < 150 ) {
			$checks[] = $this->check( 'very_short', 'info', __( 'Very short article: most semantic categories may not be assessable.', 'geo-inspector' ) );
		}
		foreach ( $snapshot['omitted'] as $o ) {
			$checks[] = $this->check(
				'omitted_block',
				'info',
				/* translators: 1: block or shortcode name, 2: reason */
				sprintf( __( '%1$s was not analyzed: %2$s.', 'geo-inspector' ), $o['name'], $o['reason'] )
			);
		}

		return array(
			'version' => self::VERSION,
			'metrics' => array(
				'words'              => $words,
				'records'            => count( $records ),
				'headings'           => $counts['heading'],
				'question_headings'  => $question_heads,
				'paragraphs'         => $counts['paragraph'],
				'lists'              => $counts['list'],
				'tables'             => $counts['table'],
				'images'             => $counts['image'],
				'internal_links'     => $links['internal'],
				'external_links'     => $links['external'],
				'external_domains'   => array_slice( array_keys( $domains ), 0, 30 ),
				'omitted_blocks'     => count( $snapshot['omitted'] ),
				'characters'         => (int) $snapshot['chars'],
				'format'             => $snapshot['format'],
			),
			'checks'  => $checks,
		);
	}

	public static function word_count( string $text ): int {
		if ( '' === $text ) {
			return 0;
		}
		return (int) preg_match_all( '/[\p{L}\p{N}][\p{L}\p{N}\'’\-]*/u', $text );
	}

	/** @return array<string,mixed> */
	private function check( string $code, string $severity, string $message, ?string $block_id = null, ?string $detail = null ): array {
		return array_filter(
			array(
				'code'     => $code,
				'severity' => $severity,
				'message'  => $message,
				'block_id' => $block_id,
				'detail'   => $detail,
			),
			static fn( $v ) => null !== $v
		);
	}
}
