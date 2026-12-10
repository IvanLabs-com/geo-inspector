<?php
/**
 * Normalized provider response. Cost is only set when the provider reported it.
 *
 * @package GeoInspector
 */

namespace GeoInspector\Providers;

defined( 'ABSPATH' ) || exit;

final class AuditResponse {
	public function __construct(
		public readonly string $content,
		public readonly string $model,
		public readonly ?string $finish_reason,
		public readonly ?string $request_id,
		public readonly ?int $input_tokens,
		public readonly ?int $output_tokens,
		public readonly ?float $cost = null,
		public readonly ?string $cost_currency = null,
		public readonly bool $structured = false,
	) {}

	public function usage(): array {
		return array(
			'model'         => $this->model,
			'finish_reason' => $this->finish_reason,
			'request_id'    => $this->request_id,
			'input_tokens'  => $this->input_tokens,
			'output_tokens' => $this->output_tokens,
			'cost'          => $this->cost,
			'cost_currency' => $this->cost_currency,
			'cost_source'   => null === $this->cost ? 'not_reported' : 'provider',
			'structured'    => $this->structured,
		);
	}
}
