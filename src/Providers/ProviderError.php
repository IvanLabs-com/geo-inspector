<?php
/**
 * Normalized provider failure.
 *
 * Error classes: auth, rate_limited, network, timeout, context_limit,
 * invalid_request, provider_unavailable, invalid_output, endpoint_blocked, not_configured.
 *
 * `billing_ambiguous` is true when the request may have reached the model and
 * been billed (e.g. timeout after sending). Such failures are never retried
 * automatically.
 *
 * @package GeoInspector
 */

namespace GeoInspector\Providers;

defined( 'ABSPATH' ) || exit;

final class ProviderError extends \RuntimeException {
	public function __construct(
		public readonly string $error_class,
		string $message,
		public readonly bool $retryable = false,
		public readonly bool $billing_ambiguous = false,
		public readonly ?int $retry_after = null,
		public readonly ?int $http_status = null,
	) {
		parent::__construct( $message );
	}
}
