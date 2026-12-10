<?php
/**
 * Deterministic aggregation. The model never sets weights or the overall score.
 *
 * @package GeoInspector
 */

namespace GeoInspector\Analysis;

defined( 'ABSPATH' ) || exit;

final class Scorer {

	public function __construct( private Rubric $rubric ) {}

	/**
	 * @param array<string,array{score:int|null}> $categories Validated model categories.
	 * @return array{overall:int|null,coverage:int,threshold:int,status:string,categories:array<int,array<string,mixed>>}
	 */
	public function score( array $categories ): array {
		$weighted   = 0;
		$applicable = 0;
		$rows       = array();

		foreach ( $this->rubric->categories as $key => $def ) {
			$score = $categories[ $key ]['score'] ?? null;
			if ( null !== $score ) {
				$score       = max( 0, min( 100, (int) $score ) );
				$weighted   += $def['weight'] * $score;
				$applicable += $def['weight'];
			}
			$rows[] = array(
				'key'    => $key,
				'label'  => $def['label'],
				'weight' => $def['weight'],
				'score'  => $score,
			);
		}

		$threshold = $this->rubric->coverage_threshold;
		$overall   = null;
		$status    = 'insufficient_evidence';
		if ( $applicable > 0 && $applicable >= $threshold ) {
			$overall = (int) round( $weighted / $applicable );
			$status  = 'scored';
		}

		return array(
			'overall'    => $overall,
			'coverage'   => $applicable, // weights sum to 100, so this is already a percentage
			'threshold'  => $threshold,
			'status'     => $status,
			'categories' => $rows,
		);
	}
}
