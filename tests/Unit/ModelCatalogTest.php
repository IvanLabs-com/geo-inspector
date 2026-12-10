<?php
namespace GeoInspector\Tests\Unit;

use GeoInspector\Providers\ModelCatalog;
use GeoInspector\Providers\OpenRouter;
use PHPUnit\Framework\TestCase;

final class ModelCatalogTest extends TestCase {
	private $saved;

	private static function m( string $id, float $in, float $out, array $extra = array() ): array {
		return array_merge(
			array(
				'name'                 => $id,
				'context_length'       => 131072,
				'created'              => 1000,
				'open_weight'          => false,
				'reasoning'            => false,
				'text_only_output'     => true,
				'expires'              => null,
				'pricing'              => array( 'prompt' => (string) ( $in / 1e6 ), 'completion' => (string) ( $out / 1e6 ) ),
				'supported_parameters' => array( 'structured_outputs', 'response_format' ),
			),
			$extra
		);
	}

	protected function setUp(): void {
		$this->saved = get_transient( OpenRouter::MODELS_TRANSIENT );
		set_transient(
			OpenRouter::MODELS_TRANSIENT,
			array(
				'mistralai/ministral-8b-old'     => self::m( 'mistralai/ministral-8b-old', 0.1, 0.1, array( 'open_weight' => true, 'created' => 100 ) ),
				'mistralai/ministral-8b-new'     => self::m( 'mistralai/ministral-8b-new', 0.15, 0.15, array( 'open_weight' => true, 'created' => 200 ) ),
				'mistralai/ministral-8b:free'    => self::m( 'mistralai/ministral-8b:free', 0, 0, array( 'open_weight' => true, 'created' => 300 ) ),
				'meta-llama/llama-3.1-8b-instruct' => self::m( 'meta-llama/llama-3.1-8b-instruct', 0.05, 0.08, array( 'open_weight' => true ) ),
				'anthropic/claude-haiku-9'       => self::m( 'anthropic/claude-haiku-9', 1, 5, array( 'reasoning' => true, 'created' => 500 ) ),
				'anthropic/claude-sonnet-9'      => self::m( 'anthropic/claude-sonnet-9', 3, 15, array( 'reasoning' => true, 'created' => 500 ) ),
				'anthropic/claude-sonnet-8'      => self::m( 'anthropic/claude-sonnet-8', 3, 15, array( 'created' => 400 ) ),
				'anthropic/claude-sonnet-10'     => self::m( 'anthropic/claude-sonnet-10', 3, 15, array( 'created' => 900, 'expires' => '2026-12-31' ) ),
				'~anthropic/claude-sonnet-latest' => self::m( '~anthropic/claude-sonnet-latest', 3, 15, array( 'created' => 999 ) ),
				'google/gemini-x-image'          => self::m( 'google/gemini-x-image', 0.1, 0.1, array( 'text_only_output' => false ) ),
				'tiny/no-schema'                 => self::m( 'tiny/no-schema', 0.01, 0.01, array( 'supported_parameters' => array() ) ),
			),
			HOUR_IN_SECONDS
		);
	}

	protected function tearDown(): void {
		false === $this->saved ? delete_transient( OpenRouter::MODELS_TRANSIENT ) : set_transient( OpenRouter::MODELS_TRANSIENT, $this->saved, HOUR_IN_SECONDS );
	}

	public function test_tiers_resolve_by_rules(): void {
		$cat    = new ModelCatalog();
		$models = $cat->models( new OpenRouter( null ) );
		$tiers  = $cat->tiers( $models, 'openrouter' );

		// Lite: first family (ministral-8b), newest eligible (not :free, not older).
		$this->assertSame( 'mistralai/ministral-8b-new', $tiers['lite']['model']['id'] );
		$this->assertSame( 'anthropic/claude-haiku-9', $tiers['balanced']['model']['id'] );
		// Pro: newest sonnet that isn't expiring and isn't a moving ~alias.
		$this->assertSame( 'anthropic/claude-sonnet-9', $tiers['pro']['model']['id'] );
	}

	public function test_eligibility_and_sorting(): void {
		$models = ( new ModelCatalog() )->models( new OpenRouter( null ) );
		$by     = array_column( $models, null, 'id' );
		$this->assertFalse( $by['tiny/no-schema']['eligible'] );
		$this->assertFalse( $by['google/gemini-x-image']['eligible'] );
		$this->assertFalse( $by['~anthropic/claude-sonnet-latest']['eligible'] );
		$this->assertFalse( $by['mistralai/ministral-8b:free']['eligible'] );
		// Eligible first, cheapest first.
		$this->assertSame( 'meta-llama/llama-3.1-8b-instruct', $models[0]['id'] );
	}

	public function test_audit_cost_math(): void {
		// 4000 in × $1/M + 1500 out × $5/M = 0.004 + 0.0075
		$this->assertEqualsWithDelta( 0.0115, ModelCatalog::audit_cost( 1.0, 5.0 ), 1e-9 );
		// Reasoning adds 1500 output tokens.
		$this->assertEqualsWithDelta( 0.019, ModelCatalog::audit_cost( 1.0, 5.0, true ), 1e-9 );
		$this->assertNull( ModelCatalog::audit_cost( null, 5.0 ), 'unknown price is never zero' );
	}

	public function test_lite_budget_enforced(): void {
		$all = get_transient( OpenRouter::MODELS_TRANSIENT );
		foreach ( array( 'mistralai/ministral-8b-old', 'mistralai/ministral-8b-new', 'meta-llama/llama-3.1-8b-instruct' ) as $id ) {
			$all[ $id ]['pricing'] = array( 'prompt' => '0.00001', 'completion' => '0.00001' ); // $10/M: way over Lite budget
		}
		set_transient( OpenRouter::MODELS_TRANSIENT, $all, HOUR_IN_SECONDS );
		$cat = new ModelCatalog();
		$this->assertNull( $cat->tiers( $cat->models( new OpenRouter( null ) ), 'openrouter' )['lite']['model'] );
	}
}
