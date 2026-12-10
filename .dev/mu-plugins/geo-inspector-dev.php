<?php
/**
 * Plugin Name: GEO Inspector DEV harness (local container only)
 * Description: Fakes provider responses so the full audit UI can be tested without spending API credits. Never ship this.
 */

defined( 'ABSPATH' ) || exit;

if ( 'local' !== wp_get_environment_type() || getenv( 'GEO_INSPECTOR_TESTS' ) ) {
	return; // never in production-like environments, never in the PHPUnit install
}

// Fake provider: only when the configured model is "dev/fake".
add_filter(
	'pre_http_request',
	static function ( $pre, $args, $url ) {
		if ( ! str_contains( $url, '/chat/completions' ) ) {
			return $pre;
		}
		$body = json_decode( (string) ( $args['body'] ?? '' ), true );
		if ( ( $body['model'] ?? '' ) !== 'dev/fake' ) {
			return $pre;
		}
		sleep( 3 ); // let the UI show the running state
		$payload = json_decode( $body['messages'][1]['content'], true );
		$blocks  = $payload['article']['blocks'];
		$first   = $blocks[0];
		$para    = null;
		foreach ( $blocks as $b ) {
			if ( 'paragraph' === $b['type'] && $b['id'] !== $first['id'] ) {
				$para = $b;
				break;
			}
		}
		$para = $para ?? $first;
		$cat  = static fn( $s, $r, $ids ) => array( 'score' => $s, 'rationale' => $r, 'block_ids' => $ids );
		$out  = array(
			'categories'        => array(
				'answerability'         => $cat( 72, 'The opening states what the subject is; several sections answer their heading questions directly.', array( $first['id'] ) ),
				'source_credibility'    => $cat( 58, 'One primary source is linked; the cost figures cite an unpublished survey.', array( $first['id'] ) ),
				'information_density'   => $cat( 80, 'Specific numbers and ranges; little filler.', array() ),
				'content_structure'     => $cat( 65, 'Clear H2 sections but one skipped heading level.', array() ),
				'entity_clarity'        => $cat( 85, 'Key terms (COP, evaporator) are named; COP is not defined inline.', array() ),
				'topical_completeness'  => $cat( null, 'Scope is not declared clearly enough to judge completeness.', array() ),
				'original_contribution' => $cat( 70, 'First-hand results from the author\'s house are reported (not verified).', array() ),
			),
			'findings'          => array(
				array( 'category' => 'source_credibility', 'severity' => 'high', 'block_id' => $first['id'], 'evidence' => mb_substr( $first['text'], 0, 60 ), 'problem' => 'Key efficiency figure depends on one source.', 'recommendation' => 'Add the report year and a second primary source; state conditions under which 3–4 kWh holds.' ),
				array( 'category' => 'answerability', 'severity' => 'medium', 'block_id' => $para['id'], 'evidence' => 'This sentence does not exist in the article', 'problem' => '(Dev harness: deliberately fake excerpt to test the "unverified" warning.)', 'recommendation' => 'Check that the UI flags this excerpt as not found.' ),
				array( 'category' => 'content_structure', 'severity' => 'low', 'block_id' => null, 'evidence' => '', 'problem' => 'No summary section.', 'recommendation' => 'Add a short “Key takeaways” list near the top.' ),
			),
			'missing_questions' => array( 'How noisy is an outdoor unit?', 'Which subsidies are available in 2026?' ),
			'limitations'       => array( 'DEV HARNESS: this is a fake response, not a model output.' ),
		);
		return array(
			'headers'  => array(),
			'body'     => wp_json_encode(
				array(
					'id'      => 'gen-dev-' . wp_generate_password( 8, false ),
					'model'   => 'dev/fake',
					'choices' => array( array( 'message' => array( 'content' => wp_json_encode( $out ) ), 'finish_reason' => 'stop' ) ),
					'usage'   => array( 'prompt_tokens' => 2100, 'completion_tokens' => 750, 'cost' => 0.00042 ),
				)
			),
			'response' => array( 'code' => 200, 'message' => 'OK' ),
			'cookies'  => array(),
			'filename' => null,
		);
	},
	10,
	3
);
