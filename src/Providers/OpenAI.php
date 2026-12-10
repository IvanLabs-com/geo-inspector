<?php
/**
 * OpenAI Chat Completions with strict JSON-schema structured output.
 *
 * @package GeoInspector
 */

namespace GeoInspector\Providers;

defined( 'ABSPATH' ) || exit;

final class OpenAI extends ChatCompletionsProvider {

	public function id(): string {
		return 'openai';
	}

	public function label(): string {
		return 'OpenAI';
	}

	protected function base_url(): string {
		return 'https://api.openai.com/v1';
	}

	// Current OpenAI models (incl. reasoning models) take max_completion_tokens.
	protected function max_tokens_field(): string {
		return 'max_completion_tokens';
	}

	public function capabilities(): ProviderCapabilities {
		// OpenAI does not report per-request cost in API responses.
		return new ProviderCapabilities( structured_output: true, reports_cost: false, lists_models: true );
	}
}
