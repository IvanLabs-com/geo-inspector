<?php
/**
 * Model catalogue: normalized model lists with rough per-audit cost, and
 * Lite / Balanced / Pro presets.
 *
 * Tiers are RULES evaluated against the live catalogue (family preference,
 * open-weight, price cap, newest first), not hardcoded IDs that go stale.
 * Choosing a tier saves the concrete model ID it resolved to, so the plugin
 * never switches model on its own later.
 *
 * Prices: OpenRouter's public list price. For OpenAI direct, the matching
 * openai/* OpenRouter list price is shown as a labelled reference.
 *
 * @package GeoInspector
 */

namespace GeoInspector\Providers;

defined( 'ABSPATH' ) || exit;

final class ModelCatalog {

	/** "Typical audit": ~1,500-word article in the JSON envelope plus prompt, rubric and schema. */
	public const TYPICAL_INPUT_TOKENS  = 4000;
	public const TYPICAL_OUTPUT_TOKENS = 1500;
	/** Extra billed output for reasoning models even at low effort (rough). */
	public const REASONING_OVERHEAD = 1500;

	public const OPENAI_TRANSIENT = 'geo_inspector_openai_models';

	/** Variants and model kinds that make no sense for this task. */
	private const EXCLUDE = '/(:batch|:free|:tee|:extended|-image|image-|audio|voxtral|codex|coder|codestral|safeguard|guard|embed|tts|whisper|search|realtime|transcribe|moderation|computer-use|-vision|nano-banana)/i';

	/**
	 * Tier rules. `families` are regexes in preference order; within the first
	 * family that has eligible models, the newest is chosen.
	 */
	public const TIERS = array(
		'lite'     => array(
			'label'       => 'Lite',
			'blurb'       => 'Cheapest. Small open-weight models (Mistral, Llama, Qwen, Gemma). Fine for structure and obvious gaps; more likely to miss nuance or misquote.',
			'open_weight' => true,
			'max_audit'   => 0.0025,
			'families'    => array( '#^mistralai/ministral-8b#', '#^mistralai/mistral-small#', '#^meta-llama/llama-4-scout#', '#^meta-llama/llama-3\.\d+-8b#', '#^qwen/qwen[\d.]*-(?:3[0-9]|[0-9])b#', '#^google/gemma#', '#^openai/gpt-[\d.]+-nano$#' ),
		),
		'balanced' => array(
			'label'       => 'Balanced',
			'blurb'       => 'Fast commercial models (Claude Haiku, GPT mini, Gemini Flash). Good quality per cent; the sensible default.',
			'open_weight' => null,
			'max_audit'   => 0.03,
			'families'    => array( '#^anthropic/claude-haiku#', '#^openai/gpt-[\d.]+-mini$#', '#^google/gemini-[\d.]+-flash$#', '#^mistralai/mistral-medium#' ),
		),
		'pro'      => array(
			'label'       => 'Pro',
			'blurb'       => 'Frontier models (Claude Sonnet/Opus, GPT, Gemini Pro). Best judgement and evidence quoting; noticeably more expensive.',
			'open_weight' => null,
			'max_audit'   => null,
			'families'    => array( '#^anthropic/claude-sonnet#', '#^openai/gpt-[\d.]+$#', '#^google/gemini-[\d.]+-pro$#', '#^anthropic/claude-opus#' ),
		),
	);

	/**
	 * @param ProviderInterface $provider Configured provider (used for authenticated /models listing).
	 * @return array<int,array<string,mixed>> Sorted by estimated audit cost (unknown last).
	 */
	public function models( ProviderInterface $provider, bool $refresh = false ): array {
		$or = OpenRouter::models( $refresh );

		if ( $provider instanceof OpenRouter ) {
			$out = array();
			foreach ( $or as $id => $m ) {
				$out[] = $this->normalize( $id, $m, 'openrouter_list' );
			}
			return $this->sort( $out );
		}

		// OpenAI / compatible: IDs from the provider; price only as a reference.
		$ids = $this->provider_ids( $provider, $refresh );
		$out = array();
		foreach ( $ids as $id ) {
			$ref = $provider instanceof OpenAI ? ( $or[ 'openai/' . $id ] ?? null ) : null;
			$out[] = $ref
				? $this->normalize( $id, $ref, 'openrouter_reference' )
				: array(
					'id'                => $id,
					'name'              => $id,
					'context_length'    => null,
					'structured_output' => null,
					'open_weight'       => null,
					'reasoning'         => false,
					'price_in'          => null,
					'price_out'         => null,
					'audit_cost'        => null,
					'price_source'      => null,
					'eligible'          => ! preg_match( self::EXCLUDE, $id ),
				);
		}
		return $this->sort( $out );
	}

	/** @return string[] */
	private function provider_ids( ProviderInterface $provider, bool $refresh ): array {
		if ( ! $provider instanceof ChatCompletionsProvider ) {
			return array();
		}
		$key = self::OPENAI_TRANSIENT . '_' . $provider->id();
		$ids = $refresh ? false : get_transient( $key );
		if ( ! is_array( $ids ) ) {
			$ids = $provider->list_models();
			if ( $ids ) {
				set_transient( $key, $ids, 12 * HOUR_IN_SECONDS );
			}
		}
		return $ids;
	}

	/** @param array<string,mixed> $m OpenRouter catalogue entry. */
	private function normalize( string $id, array $m, string $source ): array {
		$pin   = is_numeric( $m['pricing']['prompt'] ?? null ) ? (float) $m['pricing']['prompt'] * 1e6 : null;
		$pout  = is_numeric( $m['pricing']['completion'] ?? null ) ? (float) $m['pricing']['completion'] * 1e6 : null;
		$params = (array) ( $m['supported_parameters'] ?? array() );
		$row   = array(
			'id'                => $id,
			'name'              => (string) ( $m['name'] ?? $id ),
			'context_length'    => (int) ( $m['context_length'] ?? 0 ) ?: null,
			'created'           => (int) ( $m['created'] ?? 0 ),
			'structured_output' => in_array( 'structured_outputs', $params, true ),
			'open_weight'       => (bool) ( $m['open_weight'] ?? false ),
			'reasoning'         => (bool) ( $m['reasoning'] ?? false ),
			'price_in'          => $pin,
			'price_out'         => $pout,
			'price_source'      => $source,
		);
		$row['audit_cost'] = self::audit_cost( $pin, $pout, $row['reasoning'] );
		$row['eligible']   = ! preg_match( self::EXCLUDE, $id )
			&& ! str_starts_with( $id, '~' ) // moving aliases: we save concrete IDs
			&& ( $m['text_only_output'] ?? true )
			&& empty( $m['expires'] )
			&& $row['structured_output']
			&& ( $row['context_length'] ?? 0 ) >= 32000
			&& null !== $pin && null !== $pout && ( $pin > 0 || $pout > 0 );
		return $row;
	}

	/**
	 * Rough USD cost of a typical audit. Null when the price is unknown —
	 * never zero by assumption.
	 */
	public static function audit_cost( ?float $price_in_mtok, ?float $price_out_mtok, bool $reasoning = false ): ?float {
		if ( null === $price_in_mtok || null === $price_out_mtok ) {
			return null;
		}
		$out = self::TYPICAL_OUTPUT_TOKENS + ( $reasoning ? self::REASONING_OVERHEAD : 0 );
		return round( ( self::TYPICAL_INPUT_TOKENS * $price_in_mtok + $out * $price_out_mtok ) / 1e6, 6 );
	}

	/**
	 * Resolve each tier to the best eligible model in $models.
	 *
	 * @param array<int,array<string,mixed>> $models From models().
	 * @return array<string,array<string,mixed>> tier => {label, blurb, model|null}
	 */
	public function tiers( array $models, string $provider_id ): array {
		$out = array();
		foreach ( self::TIERS as $key => $rule ) {
			$out[ $key ] = array(
				'label' => $rule['label'],
				'blurb' => $rule['blurb'],
				'model' => $this->resolve( $rule, $models, $provider_id ),
			);
		}
		return $out;
	}

	private function resolve( array $rule, array $models, string $provider_id ): ?array {
		foreach ( $rule['families'] as $family ) {
			$candidates = array();
			foreach ( $models as $m ) {
				// OpenAI direct IDs have no "openai/" prefix; match as if they had.
				$match_id = 'openai' === $provider_id ? 'openai/' . $m['id'] : $m['id'];
				if ( ! $m['eligible'] || ! preg_match( $family, $match_id ) ) {
					continue;
				}
				if ( null !== $rule['open_weight'] && 'openrouter' === $provider_id && $m['open_weight'] !== $rule['open_weight'] ) {
					continue;
				}
				if ( null !== $rule['max_audit'] && ( null === $m['audit_cost'] || $m['audit_cost'] > $rule['max_audit'] ) ) {
					if ( 'openrouter' === $provider_id ) {
						continue; // price known: enforce the tier's budget
					}
				}
				$candidates[] = $m;
			}
			if ( $candidates ) {
				// Newest first; tie-break on lower cost.
				usort(
					$candidates,
					static fn( $a, $b ) => ( $b['created'] ?? 0 ) <=> ( $a['created'] ?? 0 ) ?: ( $a['audit_cost'] ?? INF ) <=> ( $b['audit_cost'] ?? INF )
				);
				return $candidates[0];
			}
		}
		return null;
	}

	/** Price for one model id (used by pre-run estimates). @return array{in:float,out:float,reasoning:bool,source:string}|null */
	public function price_for( ProviderInterface $provider, string $model ): ?array {
		$or  = OpenRouter::model_info( $provider instanceof OpenAI ? 'openai/' . $model : $model );
		if ( ! $or || $provider instanceof CompatibleProvider ) {
			return null;
		}
		if ( ! is_numeric( $or['pricing']['prompt'] ?? null ) || ! is_numeric( $or['pricing']['completion'] ?? null ) ) {
			return null;
		}
		return array(
			'in'        => (float) $or['pricing']['prompt'] * 1e6,
			'out'       => (float) $or['pricing']['completion'] * 1e6,
			'reasoning' => ! empty( $or['reasoning'] ),
			'source'    => $provider instanceof OpenAI ? 'openrouter_reference' : 'openrouter_list',
		);
	}

	private function sort( array $rows ): array {
		usort(
			$rows,
			static fn( $a, $b ) => ( $b['eligible'] <=> $a['eligible'] ) ?: ( ( $a['audit_cost'] ?? INF ) <=> ( $b['audit_cost'] ?? INF ) ) ?: strcmp( $a['id'], $b['id'] )
		);
		return $rows;
	}
}
