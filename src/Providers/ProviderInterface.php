<?php
/**
 * @package GeoInspector
 */

namespace GeoInspector\Providers;

defined( 'ABSPATH' ) || exit;

interface ProviderInterface {

	public function id(): string;

	public function label(): string;

	/** Host the article is sent to, shown to the user before every audit. */
	public function destination_host(): string;

	public function capabilities(): ProviderCapabilities;

	/** @throws ProviderError */
	public function analyze( AuditRequest $request ): AuditResponse;

	/**
	 * Cheap authenticated call that sends no article content.
	 *
	 * @return array{ok:bool,message:string,details?:array<string,mixed>}
	 */
	public function test_connection(): array;
}
