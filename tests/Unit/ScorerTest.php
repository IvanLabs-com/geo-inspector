<?php
namespace GeoInspector\Tests\Unit;

use GeoInspector\Analysis\Rubric;
use GeoInspector\Analysis\Scorer;
use PHPUnit\Framework\TestCase;

final class ScorerTest extends TestCase {
	private Scorer $scorer;

	protected function setUp(): void {
		$this->scorer = new Scorer( Rubric::load( GEO_INSPECTOR_DIR . 'resources/rubrics/v1.json' ) );
	}

	private function cats( array $scores ): array {
		$keys = array( 'answerability', 'source_credibility', 'information_density', 'content_structure', 'entity_clarity', 'topical_completeness', 'original_contribution' );
		$out  = array();
		foreach ( $keys as $i => $k ) {
			$out[ $k ] = array( 'score' => $scores[ $i ] );
		}
		return $out;
	}

	public function test_full_coverage_weighted_average(): void {
		// 20*80 + 20*60 + 15*70 + 15*90 + 10*50 + 10*40 + 10*100 = 7100 / 100
		$r = $this->scorer->score( $this->cats( array( 80, 60, 70, 90, 50, 40, 100 ) ) );
		$this->assertSame( 71, $r['overall'] );
		$this->assertSame( 100, $r['coverage'] );
		$this->assertSame( 'scored', $r['status'] );
	}

	public function test_nulls_reduce_coverage_and_renormalize(): void {
		// originality + credibility null → coverage 70, exactly at threshold.
		$r = $this->scorer->score( $this->cats( array( 100, null, 50, 50, 50, 50, null ) ) );
		$this->assertSame( 70, $r['coverage'] );
		$this->assertSame( (int) round( ( 2000 + 750 + 750 + 500 + 500 ) / 70 ), $r['overall'] );
	}

	public function test_below_threshold_suppresses_overall(): void {
		$r = $this->scorer->score( $this->cats( array( 100, null, 50, null, 50, 50, null ) ) );
		$this->assertSame( 55, $r['coverage'] );
		$this->assertNull( $r['overall'] );
		$this->assertSame( 'insufficient_evidence', $r['status'] );
	}

	public function test_all_null(): void {
		$r = $this->scorer->score( $this->cats( array_fill( 0, 7, null ) ) );
		$this->assertNull( $r['overall'] );
		$this->assertSame( 0, $r['coverage'] );
	}

	public function test_out_of_range_scores_clamped(): void {
		$r = $this->scorer->score( $this->cats( array( 150, -5, 100, 100, 100, 100, 100 ) ) );
		$this->assertSame( 80, $r['overall'] ); // (20*100 + 0 + 60*100)/100
	}
}
