<?php
/**
 * @package GeoInspector
 */

namespace GeoInspector\Providers;

defined( 'ABSPATH' ) || exit;

final class AuditRequest {
	/**
	 * @param array<int,array{role:string,content:string}> $messages
	 * @param array<string,mixed>                          $schema JSON schema for structured output.
	 */
	public function __construct(
		public readonly string $model,
		public readonly array $messages,
		public readonly array $schema,
		public readonly int $max_output_tokens,
		public readonly int $timeout,
	) {}
}
