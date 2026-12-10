<?php
/**
 * A provider error that still carries a (billed) response, so usage can be recorded.
 *
 * @package GeoInspector
 */

namespace GeoInspector\Providers;

defined( 'ABSPATH' ) || exit;

final class AuditResponseError extends \RuntimeException {
	public function __construct( public readonly string $error_class, string $message, public readonly AuditResponse $response ) {
		parent::__construct( $message );
	}
}
