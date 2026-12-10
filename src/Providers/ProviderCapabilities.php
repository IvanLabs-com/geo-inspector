<?php
/**
 * @package GeoInspector
 */

namespace GeoInspector\Providers;

defined( 'ABSPATH' ) || exit;

final class ProviderCapabilities {
	public function __construct(
		public readonly bool $structured_output,
		public readonly bool $reports_cost,
		public readonly bool $lists_models,
	) {}

	public function to_array(): array {
		return array(
			'structured_output' => $this->structured_output,
			'reports_cost'      => $this->reports_cost,
			'lists_models'      => $this->lists_models,
		);
	}
}
