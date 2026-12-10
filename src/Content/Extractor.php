<?php
/**
 * Builds a normalized, hashable snapshot of a saved post.
 *
 * @package GeoInspector
 */

namespace GeoInspector\Content;

defined( 'ABSPATH' ) || exit;

final class Extractor {

	/**
	 * @return array<string,mixed> Snapshot: meta + records + omitted + hash + stats.
	 */
	public function snapshot( \WP_Post $post ): array {
		$norm = ( new Normalizer() )->normalize( (string) $post->post_content );

		$language = get_locale();
		/** Filter the article language (e.g. from a multilingual plugin). */
		$language = (string) apply_filters( 'geo_inspector_post_language', $language, $post );

		$meta = array(
			'title'         => html_entity_decode( wp_strip_all_tags( (string) $post->post_title ), ENT_QUOTES, 'UTF-8' ),
			'excerpt'       => html_entity_decode( wp_strip_all_tags( (string) $post->post_excerpt ), ENT_QUOTES, 'UTF-8' ),
			'language'      => $language,
			'post_type'     => $post->post_type,
			'status'        => $post->post_status,
			'published_gmt' => '0000-00-00 00:00:00' === $post->post_date_gmt ? null : $post->post_date_gmt,
			'modified_gmt'  => $post->post_modified_gmt,
			'permalink'     => 'publish' === $post->post_status ? get_permalink( $post ) : null,
			'site_host'     => wp_parse_url( home_url(), PHP_URL_HOST ),
		);

		$chars = mb_strlen( $meta['title'] ) + mb_strlen( $meta['excerpt'] );
		foreach ( $norm['records'] as $r ) {
			$chars += mb_strlen( (string) $r['text'] );
		}

		return array(
			'meta'    => $meta,
			'format'  => $norm['format'],
			'records' => $norm['records'],
			'omitted' => $norm['omitted'],
			'chars'   => $chars,
			'hash'    => self::hash( $meta, $norm['records'] ),
		);
	}

	/**
	 * SHA-256 over canonical content only (title, excerpt, record type/text/links).
	 * Status or modified-date changes alone do not make an audit stale.
	 *
	 * @param array<string,mixed>            $meta
	 * @param array<int,array<string,mixed>> $records
	 */
	public static function hash( array $meta, array $records ): string {
		$canon = array(
			't' => $meta['title'],
			'e' => $meta['excerpt'],
			'r' => array_map(
				static fn( $r ) => array( $r['type'], $r['text'], array_map( static fn( $l ) => $l['href'], $r['links'] ) ),
				$records
			),
		);
		return hash( 'sha256', (string) wp_json_encode( $canon, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) );
	}
}
