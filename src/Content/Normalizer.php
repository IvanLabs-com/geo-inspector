<?php
/**
 * Turns saved post content (Gutenberg blocks or classic HTML) into ordered,
 * evidence-addressable records. Never renders blocks or executes shortcodes.
 *
 * Record shape:
 *   { id, type, text, links:[{href,text}], heading_path:[...], level?, block_path:[int...], block_name }
 *
 * @package GeoInspector
 */

namespace GeoInspector\Content;

defined( 'ABSPATH' ) || exit;

final class Normalizer {

	/** Container blocks: walk their inner blocks. */
	private const CONTAINERS = array(
		'core/group', 'core/columns', 'core/column', 'core/cover', 'core/media-text',
		'core/details', 'core/quote', 'core/pullquote', 'core/list', 'core/row', 'core/stack',
	);

	/** Blocks that carry no article content. */
	private const DECORATIVE = array(
		'core/spacer', 'core/separator', 'core/buttons', 'core/button', 'core/social-links',
		'core/social-link', 'core/navigation', 'core/site-logo', 'core/site-title', 'core/site-tagline',
		'core/more', 'core/nextpage', 'core/loginout', 'core/search',
	);

	/** Blocks whose content lives elsewhere (embeds, media, dynamic queries). */
	private const OMIT_WITH_REASON = array(
		'core/embed'      => 'external embed',
		'core/video'      => 'video',
		'core/audio'      => 'audio',
		'core/file'       => 'file download',
		'core/shortcode'  => 'shortcode (not executed)',
		'core/block'      => 'reusable/synced pattern (not expanded)',
		'core/query'      => 'dynamic query loop',
		'core/latest-posts' => 'dynamic block',
		'core/rss'        => 'dynamic block',
		'core/calendar'   => 'dynamic block',
	);

	private const DROP_TAGS = array( 'script', 'style', 'noscript', 'nav', 'iframe', 'form', 'button', 'svg', 'template', 'object', 'embed', 'input', 'select', 'textarea' );

	/** @var array<int,array<string,mixed>> */
	private array $records = array();
	/** @var array<int,array{name:string,reason:string,block_path:int[]}> */
	private array $omitted = array();
	/** @var array<int,array{level:int,text:string}> */
	private array $heading_stack = array();
	private int $counter = 0;

	/**
	 * @return array{records:array<int,array<string,mixed>>,omitted:array<int,array<string,mixed>>,format:string}
	 */
	public function normalize( string $content ): array {
		$this->records       = array();
		$this->omitted       = array();
		$this->heading_stack = array();
		$this->counter       = 0;

		if ( function_exists( 'has_blocks' ) && has_blocks( $content ) ) {
			$this->walk_blocks( parse_blocks( $content ), array() );
			$format = 'blocks';
		} else {
			$this->parse_html( wpautop( $this->strip_shortcodes( $content ) ), array(), 'classic' );
			$format = 'classic';
		}

		return array(
			'records' => $this->records,
			'omitted' => $this->omitted,
			'format'  => $format,
		);
	}

	/**
	 * @param array<int,array<string,mixed>> $blocks
	 * @param int[]                          $path
	 */
	private function walk_blocks( array $blocks, array $path ): void {
		$index = 0;
		foreach ( $blocks as $block ) {
			$name = $block['blockName'] ?? null;
			$html = (string) ( $block['innerHTML'] ?? '' );

			// The editor drops whitespace-only freeform chunks between blocks, so
			// they must not consume an index or paths would not match clientIds.
			if ( null === $name && '' === trim( $html ) ) {
				continue;
			}
			$here = array_merge( $path, array( $index ) );
			++$index;

			if ( null === $name || 'core/freeform' === $name ) {
				$this->parse_html( wpautop( $this->strip_shortcodes( $html ) ), $here, 'core/freeform' );
				continue;
			}
			if ( in_array( $name, self::DECORATIVE, true ) ) {
				continue;
			}
			if ( isset( self::OMIT_WITH_REASON[ $name ] ) ) {
				$this->omit( $name, self::OMIT_WITH_REASON[ $name ], $here );
				continue;
			}

			$inner = $block['innerBlocks'] ?? array();
			if ( in_array( $name, self::CONTAINERS, true ) || ! empty( $inner ) ) {
				// Some containers have their own text (quote citation, details
				// summary, cover caption). <summary> precedes the inner content;
				// citations and captions follow it, matching reading order.
				$own = $this->container_own_html( $block );
				$own_first = (bool) preg_match( '#^\s*<summary#i', $own );
				if ( $own_first ) {
					$this->parse_html( $own, $here, $name );
				}
				if ( 'core/list' === $name ) {
					$this->add_list_from_blocks( $inner, $here );
				} else {
					$this->walk_blocks( $inner, $here );
				}
				if ( ! $own_first && '' !== trim( wp_strip_all_tags( $own ) ) ) {
					$this->parse_html( $own, $here, $name );
				}
				continue;
			}

			if ( '' === trim( $html ) ) {
				// Saved without markup: rendered at runtime (dynamic) – we don't render it.
				$this->omit( $name, 'dynamic block (not rendered)', $here );
				continue;
			}

			if ( str_contains( $html, '[' ) ) {
				$html = $this->strip_shortcodes( $html );
			}
			$this->parse_html( $html, $here, $name );
		}
	}

	/** Text of a container block that is not inside an inner block (innerContent string parts). */
	private function container_own_html( array $block ): string {
		$parts = array();
		foreach ( (array) ( $block['innerContent'] ?? array() ) as $chunk ) {
			if ( is_string( $chunk ) ) {
				$parts[] = $chunk;
			}
		}
		$html = implode( '', $parts );
		// Only keep meaningful own content: captions, citations, summaries.
		if ( preg_match_all( '#<(cite|summary|figcaption)[^>]*>.*?</\1>#is', $html, $m ) ) {
			return implode( "\n", $m[0] );
		}
		return '';
	}

	/** core/list v2 stores items as core/list-item inner blocks; collapse into one record. */
	private function add_list_from_blocks( array $items, array $path ): void {
		$lines = array();
		$links = array();
		foreach ( $items as $item ) {
			if ( ( $item['blockName'] ?? '' ) !== 'core/list-item' ) {
				continue;
			}
			$doc = $this->load_fragment( (string) ( $item['innerHTML'] ?? '' ) );
			if ( ! $doc ) {
				continue;
			}
			$lines[] = '- ' . $this->text_of( $doc->documentElement );
			$links   = array_merge( $links, $this->links_of( $doc->documentElement ) );
			if ( ! empty( $item['innerBlocks'] ) ) {
				foreach ( $item['innerBlocks'] as $nested ) {
					if ( 'core/list' === ( $nested['blockName'] ?? '' ) ) {
						foreach ( $nested['innerBlocks'] ?? array() as $sub ) {
							$sdoc = $this->load_fragment( (string) ( $sub['innerHTML'] ?? '' ) );
							if ( $sdoc ) {
								$lines[] = '  - ' . $this->text_of( $sdoc->documentElement );
							}
						}
					}
				}
			}
		}
		if ( $lines ) {
			$this->add( 'list', implode( "\n", $lines ), $links, $path, 'core/list' );
		}
	}

	private function parse_html( string $html, array $path, string $block_name ): void {
		$doc = $this->load_fragment( $html );
		if ( ! $doc ) {
			return;
		}
		$this->walk_dom( $doc->documentElement, $path, $block_name );
	}

	private function walk_dom( \DOMNode $node, array $path, string $block_name ): void {
		foreach ( iterator_to_array( $node->childNodes ) as $child ) {
			if ( ! $child instanceof \DOMElement ) {
				if ( $child instanceof \DOMText && '' !== trim( $child->textContent ) && $node->nodeName === 'body' ) {
					$this->add( 'paragraph', $this->clean( $child->textContent ), array(), $path, $block_name );
				}
				continue;
			}
			$tag = strtolower( $child->tagName );
			if ( in_array( $tag, self::DROP_TAGS, true ) ) {
				continue;
			}
			switch ( $tag ) {
				case 'h1':
				case 'h2':
				case 'h3':
				case 'h4':
				case 'h5':
				case 'h6':
					$level = (int) $tag[1];
					$text  = $this->text_of( $child );
					if ( '' !== $text ) {
						while ( $this->heading_stack && end( $this->heading_stack )['level'] >= $level ) {
							array_pop( $this->heading_stack );
						}
						$this->add( 'heading', $text, $this->links_of( $child ), $path, $block_name, array( 'level' => $level ) );
						$this->heading_stack[] = array( 'level' => $level, 'text' => $text );
					}
					break;
				case 'p':
					$this->add( 'paragraph', $this->text_of( $child ), $this->links_of( $child ), $path, $block_name );
					break;
				case 'ul':
				case 'ol':
					$this->add( 'list', $this->list_text( $child ), $this->links_of( $child ), $path, $block_name, array( 'ordered' => 'ol' === $tag ) );
					break;
				case 'table':
					$this->add( 'table', $this->table_text( $child ), $this->links_of( $child ), $path, $block_name );
					break;
				case 'blockquote':
					$this->add( 'quote', $this->text_of( $child ), $this->links_of( $child ), $path, $block_name );
					break;
				case 'pre':
					$this->add( 'code', trim( $child->textContent ), array(), $path, $block_name );
					break;
				case 'figcaption':
				case 'cite':
				case 'summary':
					$this->add( 'caption', $this->text_of( $child ), $this->links_of( $child ), $path, $block_name );
					break;
				case 'img':
					$alt = trim( (string) $child->getAttribute( 'alt' ) );
					$this->add( 'image', $alt, array(), $path, $block_name, array( 'has_alt' => '' !== $alt ), true );
					break;
				case 'dl':
					$this->add( 'list', $this->text_of( $child ), $this->links_of( $child ), $path, $block_name );
					break;
				default:
					// div, figure, section, span, a, etc. – descend.
					$this->walk_dom( $child, $path, $block_name );
			}
		}
	}

	private function list_text( \DOMElement $list, int $depth = 0 ): string {
		$lines = array();
		foreach ( $list->childNodes as $li ) {
			if ( ! $li instanceof \DOMElement || 'li' !== strtolower( $li->tagName ) ) {
				continue;
			}
			$own = '';
			$sub = array();
			foreach ( $li->childNodes as $c ) {
				if ( $c instanceof \DOMElement && in_array( strtolower( $c->tagName ), array( 'ul', 'ol' ), true ) ) {
					$sub[] = $this->list_text( $c, $depth + 1 );
				} else {
					$own .= ' ' . $c->textContent;
				}
			}
			$lines[] = str_repeat( '  ', $depth ) . '- ' . $this->clean( $own );
			foreach ( $sub as $s ) {
				$lines[] = $s;
			}
		}
		return implode( "\n", $lines );
	}

	private function table_text( \DOMElement $table ): string {
		$rows = array();
		foreach ( $table->getElementsByTagName( 'tr' ) as $tr ) {
			$cells = array();
			foreach ( $tr->childNodes as $cell ) {
				if ( $cell instanceof \DOMElement && in_array( strtolower( $cell->tagName ), array( 'td', 'th' ), true ) ) {
					$cells[] = $this->clean( $cell->textContent );
				}
			}
			if ( $cells ) {
				$rows[] = implode( ' | ', $cells );
			}
		}
		$caption = $table->getElementsByTagName( 'caption' )->item( 0 );
		if ( $caption ) {
			array_unshift( $rows, 'Caption: ' . $this->clean( $caption->textContent ) );
		}
		return implode( "\n", $rows );
	}

	/** @return array<int,array{href:string,text:string}> */
	private function links_of( \DOMNode $node ): array {
		$out = array();
		if ( ! $node instanceof \DOMElement ) {
			return $out;
		}
		foreach ( $node->getElementsByTagName( 'a' ) as $a ) {
			$href = trim( (string) $a->getAttribute( 'href' ) );
			if ( '' === $href || str_starts_with( $href, '#' ) || preg_match( '/^(javascript|data|vbscript):/i', $href ) ) {
				continue;
			}
			$out[] = array(
				'href' => esc_url_raw( $href ),
				'text' => $this->clean( $a->textContent ),
				'rel'  => strtolower( trim( (string) $a->getAttribute( 'rel' ) ) ),
			);
		}
		return $out;
	}

	private function text_of( \DOMNode $node ): string {
		if ( $node instanceof \DOMElement ) {
			// Remove dropped tags before reading text.
			foreach ( self::DROP_TAGS as $tag ) {
				foreach ( iterator_to_array( $node->getElementsByTagName( $tag ) ) as $bad ) {
					$bad->parentNode?->removeChild( $bad );
				}
			}
			// <br> → newline-ish space.
			foreach ( iterator_to_array( $node->getElementsByTagName( 'br' ) ) as $br ) {
				$br->parentNode?->replaceChild( $node->ownerDocument->createTextNode( ' ' ), $br );
			}
		}
		return $this->clean( $node->textContent );
	}

	private function clean( string $text ): string {
		$text = html_entity_decode( $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		$text = preg_replace( '/[\x{00A0}\s]+/u', ' ', $text ) ?? $text;
		return trim( $text );
	}

	private function strip_shortcodes( string $html ): string {
		if ( ! function_exists( 'get_shortcode_regex' ) || ! str_contains( $html, '[' ) ) {
			return $html;
		}
		global $shortcode_tags;
		if ( empty( $shortcode_tags ) ) {
			return $html;
		}
		$regex = get_shortcode_regex();
		return (string) preg_replace_callback(
			'/' . $regex . '/',
			function ( array $m ): string {
				if ( '[' === $m[1] && ']' === $m[6] ) {
					return substr( $m[0], 1, -1 ); // escaped [[shortcode]]
				}
				$this->omit( 'shortcode:' . $m[2], 'shortcode (not executed)', array() );
				return '';
			},
			$html
		);
	}

	private function load_fragment( string $html ): ?\DOMDocument {
		if ( '' === trim( $html ) ) {
			return null;
		}
		$doc  = new \DOMDocument();
		$prev = libxml_use_internal_errors( true );
		// LIBXML_NONET: never fetch external entities/DTDs.
		$ok = $doc->loadHTML( '<?xml encoding="UTF-8"?><html><body>' . $html . '</body></html>', LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING );
		libxml_clear_errors();
		libxml_use_internal_errors( $prev );
		if ( ! $ok ) {
			return null;
		}
		$body = $doc->getElementsByTagName( 'body' )->item( 0 );
		if ( ! $body ) {
			return null;
		}
		// Re-root at <body> so walk_dom sees content nodes directly.
		$fresh = new \DOMDocument();
		$fresh->appendChild( $fresh->importNode( $body, true ) );
		return $fresh;
	}

	private function omit( string $name, string $reason, array $path ): void {
		$this->omitted[] = array( 'name' => $name, 'reason' => $reason, 'block_path' => $path );
	}

	/**
	 * @param array<int,array<string,string>> $links
	 * @param array<string,mixed>             $extra
	 */
	private function add( string $type, string $text, array $links, array $path, string $block_name, array $extra = array(), bool $allow_empty = false ): void {
		if ( '' === $text && ! $allow_empty ) {
			return;
		}
		++$this->counter;
		$heading_path = array_map( static fn( $h ) => $h['text'], $this->heading_stack );
		if ( 'heading' === $type ) {
			$heading_path = array_map( static fn( $h ) => $h['text'], $this->heading_stack ); // parents only
		}
		$this->records[] = array_merge(
			array(
				'id'           => sprintf( 'b%04d', $this->counter ),
				'type'         => $type,
				'text'         => $text,
				'links'        => $links,
				'heading_path' => $heading_path,
				'block_path'   => $path,
				'block_name'   => $block_name,
			),
			$extra
		);
	}
}
