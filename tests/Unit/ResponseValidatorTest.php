<?php
namespace GeoInspector\Tests\Unit;

use GeoInspector\Analysis\ResponseValidator;
use GeoInspector\Analysis\SchemaValidator;
use PHPUnit\Framework\TestCase;

final class ResponseValidatorTest extends TestCase {
	private ResponseValidator $v;
	private array $records = array(
		array( 'id' => 'b0001', 'type' => 'paragraph', 'text' => 'Heat pumps deliver 3 to 4 kWh of heat per kWh, according to the IEA.' ),
		array( 'id' => 'b0002', 'type' => 'heading', 'text' => 'Costs in 2026' ),
	);

	protected function setUp(): void {
		$this->v = new ResponseValidator( SchemaValidator::from_file( GEO_INSPECTOR_DIR . 'resources/schemas/audit-v1.json' ) );
	}

	public static function valid( array $override = array() ): array {
		$cat  = array( 'score' => 70, 'rationale' => 'ok', 'block_ids' => array( 'b0001' ) );
		$base = array(
			'categories'        => array_fill_keys( array( 'answerability', 'source_credibility', 'information_density', 'content_structure', 'entity_clarity', 'topical_completeness', 'original_contribution' ), $cat ),
			'findings'          => array(),
			'missing_questions' => array( 'How loud is it?' ),
			'limitations'       => array(),
		);
		return array_replace_recursive( $base, $override );
	}

	private function run_validate( array $data ): array {
		$parsed = $this->v->parse( (string) wp_json_encode( $data ) );
		$this->assertInstanceOf( \stdClass::class, $parsed );
		return $this->v->validate( $parsed, $this->records );
	}

	public function test_valid_payload_passes(): void {
		$r = $this->run_validate( self::valid() );
		$this->assertTrue( $r['ok'], implode( ',', $r['errors'] ) );
	}

	public function test_missing_category_fails(): void {
		$d = self::valid();
		unset( $d['categories']['entity_clarity'] );
		$this->assertFalse( $this->run_validate( $d )['ok'] );
	}

	public function test_extra_property_fails(): void {
		$d = self::valid();
		$d['overall_score'] = 100; // model must not set the aggregate
		$r = $this->run_validate( $d );
		$this->assertFalse( $r['ok'] );
		$this->assertStringContainsString( 'unexpected property', implode( ' ', $r['errors'] ) );
	}

	public function test_score_out_of_range_fails(): void {
		$this->assertFalse( $this->run_validate( self::valid( array( 'categories' => array( 'answerability' => array( 'score' => 101 ) ) ) ) )['ok'] );
	}

	public function test_bad_enum_fails(): void {
		$d               = self::valid();
		$d['findings'][] = array( 'category' => 'answerability', 'severity' => 'critical', 'block_id' => null, 'evidence' => '', 'problem' => 'p', 'recommendation' => 'r' );
		$this->assertFalse( $this->run_validate( $d )['ok'] );
	}

	public function test_too_many_findings_fails(): void {
		$d             = self::valid();
		$f             = array( 'category' => 'answerability', 'severity' => 'low', 'block_id' => null, 'evidence' => '', 'problem' => 'p', 'recommendation' => 'r' );
		$d['findings'] = array_fill( 0, 31, $f );
		$this->assertFalse( $this->run_validate( $d )['ok'] );
	}

	public function test_evidence_verification_and_invalid_blocks(): void {
		$d             = self::valid( array( 'categories' => array( 'answerability' => array( 'block_ids' => array( 'b0001', 'b9999' ) ) ) ) );
		$d['findings'] = array(
			array( 'category' => 'answerability', 'severity' => 'low', 'block_id' => 'b0001', 'evidence' => '3 to 4 kWh of heat', 'problem' => 'p', 'recommendation' => 'r' ),
			array( 'category' => 'source_credibility', 'severity' => 'high', 'block_id' => 'b0001', 'evidence' => 'invented quote', 'problem' => 'p', 'recommendation' => 'r' ),
			array( 'category' => 'entity_clarity', 'severity' => 'medium', 'block_id' => 'b9999', 'evidence' => 'x', 'problem' => 'p', 'recommendation' => 'r' ),
			array( 'category' => 'topical_completeness', 'severity' => 'medium', 'block_id' => null, 'evidence' => '', 'problem' => 'p', 'recommendation' => 'r' ),
		);
		$r = $this->run_validate( $d );
		$this->assertTrue( $r['ok'] );
		$by = array_column( $r['result']['findings'], 'evidence_status', 'category' );
		$this->assertSame( 'verified', $by['answerability'] );
		$this->assertSame( 'unverified', $by['source_credibility'] );
		$this->assertSame( 'invalid_block', $by['entity_clarity'] );
		$this->assertSame( 'none', $by['topical_completeness'] );
		$this->assertSame( array( 'b0001' ), $r['result']['categories']['answerability']['block_ids'] );
		$this->assertGreaterThan( 0, $r['result']['dropped_block_ids'] );
		$this->assertSame( 'high', $r['result']['findings'][0]['severity'], 'findings sorted by severity' );
	}

	#[\PHPUnit\Framework\Attributes\DataProvider( 'evidence_cases' )]
	public function test_evidence_tolerance( string $block_text, string $excerpt, string $expected ): void {
		$records       = array( array( 'id' => 'b0001', 'type' => 'paragraph', 'text' => $block_text ) );
		$d             = self::valid();
		$d['findings'] = array( array( 'category' => 'answerability', 'severity' => 'low', 'block_id' => 'b0001', 'evidence' => $excerpt, 'problem' => 'p', 'recommendation' => 'r' ) );
		$r             = $this->v->validate( $this->v->parse( (string) wp_json_encode( $d ) ), $records );
		$this->assertSame( $expected, $r['result']['findings'][0]['evidence_status'] );
	}

	public static function evidence_cases(): array {
		$t = 'The “best” heat pumps — per the IEA — deliver 3–4 kWh.';
		return array(
			'exact'                 => array( $t, 'deliver 3–4 kWh', 'verified' ),
			'straightened quotes'   => array( $t, 'The "best" heat pumps', 'verified' ),
			'ascii dashes'          => array( $t, 'heat pumps - per the IEA - deliver 3-4 kWh', 'verified' ),
			'case + spacing'        => array( $t, "the  “BEST”\nheat pumps", 'verified' ),
			'wrapped in quotes'     => array( $t, '"deliver 3–4 kWh."', 'verified' ),
			'extra word appended'   => array( $t, 'deliver 3–4 kWh daily', 'unverified' ),
			'leading ellipsis'      => array( $t, '…per the IEA — deliver', 'verified' ),
			'elided middle'         => array( $t, 'The “best” heat pumps … deliver 3–4 kWh', 'verified' ),
			'elided wrong order'    => array( $t, 'deliver 3–4 kWh … The “best” heat pumps', 'unverified' ),
			'elided tiny fragment'  => array( $t, 'The … kWh', 'unverified' ),
			'paraphrase'            => array( $t, 'the best heat pumps deliver 3 to 4 kWh', 'unverified' ),
			'number changed'        => array( $t, 'deliver 3–5 kWh', 'unverified' ),
			'only punctuation'      => array( $t, '…', 'unverified' ),
		);
	}

	public function test_parse_handles_fences_and_rejects_garbage(): void {
		$this->assertInstanceOf( \stdClass::class, $this->v->parse( "```json\n{\"a\":1}\n```" ) );
		$this->assertIsString( $this->v->parse( 'Sure! Here is the JSON: {"a":1}' ) );
		$this->assertIsString( $this->v->parse( '{"a":' ) );
		$this->assertIsString( $this->v->parse( '[1,2]' ) );
		$this->assertIsString( $this->v->parse( str_repeat( ' ', ResponseValidator::MAX_BYTES + 1 ) ) );
	}
}
