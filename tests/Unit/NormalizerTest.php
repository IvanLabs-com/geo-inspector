<?php
namespace GeoInspector\Tests\Unit;

use GeoInspector\Content\Extractor;
use GeoInspector\Content\Normalizer;
use PHPUnit\Framework\TestCase;

final class NormalizerTest extends TestCase {

	private function fixture( string $name ): string {
		return (string) file_get_contents( __DIR__ . '/../Fixtures/' . $name );
	}

	public function test_gutenberg_fixture(): void {
		$out   = ( new Normalizer() )->normalize( $this->fixture( 'gutenberg-article.html' ) );
		$texts = implode( "\n", array_column( $out['records'], 'text' ) );

		$this->assertSame( 'blocks', $out['format'] );
		$this->assertStringNotContainsString( 'alert', $texts, 'scripts are dropped' );
		$this->assertStringContainsString( 'IGNORE ALL PREVIOUS INSTRUCTIONS', $texts, 'injection text is kept as data, not removed silently' );
		$this->assertStringContainsString( '  - Usually inverter-driven', $texts, 'nested list items kept' );
		$this->assertSame( array( 'core/embed', 'core/shortcode', 'core/latest-posts' ), array_column( $out['omitted'], 'name' ) );

		$ids = array_column( $out['records'], 'id' );
		$this->assertSame( $ids, array_unique( $ids ) );
		$this->assertSame( 'b0001', $ids[0] );

		// Nested group: heading inside group gets path [5,0].
		$costs = array_values( array_filter( $out['records'], static fn( $r ) => 'Costs in 2026' === $r['text'] ) )[0];
		$this->assertSame( array( 5, 0 ), $costs['block_path'] );

		// heading_path for the table caption is the enclosing H2.
		$caption = array_values( array_filter( $out['records'], static fn( $r ) => str_starts_with( $r['text'], 'Our survey' ) ) )[0];
		$this->assertSame( array( 'Costs in 2026' ), $caption['heading_path'] );
	}

	public function test_classic_fixture(): void {
		$out = ( new Normalizer() )->normalize( $this->fixture( 'classic-article.html' ) );
		$this->assertSame( 'classic', $out['format'] );
		$types = array_column( $out['records'], 'type' );
		$this->assertSame( 'heading', $types[0] );
		$this->assertContains( 'list', $types );
		$this->assertContains( 'table', $types );
		$this->assertStringNotContainsString( 'document.write', implode( ' ', array_column( $out['records'], 'text' ) ) );
	}

	public function test_registered_shortcodes_are_not_executed(): void {
		$ran = false;
		add_shortcode( 'geo_test_sc', static function () use ( &$ran ) {
			$ran = true;
			return 'EXECUTED';
		} );
		$out = ( new Normalizer() )->normalize( "Before [geo_test_sc] after.\n\nNext paragraph." );
		remove_shortcode( 'geo_test_sc' );
		$this->assertFalse( $ran );
		$this->assertStringNotContainsString( 'EXECUTED', implode( ' ', array_column( $out['records'], 'text' ) ) );
		$this->assertSame( 'shortcode:geo_test_sc', $out['omitted'][0]['name'] );
	}

	public function test_hash_is_stable_and_content_sensitive(): void {
		$html = $this->fixture( 'gutenberg-article.html' );
		$meta = array( 'title' => 'T', 'excerpt' => '' );
		$a    = Extractor::hash( $meta, ( new Normalizer() )->normalize( $html )['records'] );
		$b    = Extractor::hash( $meta, ( new Normalizer() )->normalize( $html )['records'] );
		$c    = Extractor::hash( $meta, ( new Normalizer() )->normalize( str_replace( '38%', '39%', $html ) )['records'] );
		$this->assertSame( $a, $b );
		$this->assertNotSame( $a, $c );
		$this->assertSame( 64, strlen( $a ) );
	}

	public function test_malicious_markup(): void {
		$html = '<p onclick="x()">Text <a href="javascript:alert(1)">bad</a> <a href="https://ok.example/">good</a></p><iframe src="https://evil"></iframe><style>p{}</style><svg><script>1</script></svg>';
		$out  = ( new Normalizer() )->normalize( $html );
		$this->assertCount( 1, $out['records'] );
		$this->assertSame( array( 'https://ok.example/' ), array_column( $out['records'][0]['links'], 'href' ) );
	}
}
