<?php
namespace GeoInspector\Tests;

/**
 * Intercepts wp_remote_* calls. Each queued item is either a WP_Error or
 * [status, body-array|string, headers]. Records requests for assertions.
 */
final class FakeHttp {
	public static array $queue = array();
	public static array $requests = array();

	public static function install(): void {
		self::$queue    = array();
		self::$requests = array();
		add_filter( 'pre_http_request', array( self::class, 'handle' ), 10, 3 );
	}

	public static function uninstall(): void {
		remove_filter( 'pre_http_request', array( self::class, 'handle' ), 10 );
	}

	public static function push( ...$items ): void {
		foreach ( $items as $i ) {
			self::$queue[] = $i;
		}
	}

	public static function handle( $pre, array $args, string $url ) {
		if ( str_contains( $url, 'wp-cron.php' ) ) {
			// spawn_cron() loopback: not a provider call.
			return array( 'headers' => array(), 'body' => '', 'response' => array( 'code' => 200, 'message' => '' ), 'cookies' => array(), 'filename' => null );
		}
		self::$requests[] = array( 'url' => $url, 'args' => $args );
		$next = array_shift( self::$queue );
		if ( null === $next ) {
			return new \WP_Error( 'http_request_failed', 'FakeHttp: no response queued for ' . $url );
		}
		if ( $next instanceof \WP_Error ) {
			return $next;
		}
		[ $status, $body, $headers ] = array_pad( $next, 3, array() );
		return array(
			'headers'  => new \WpOrg\Requests\Utility\CaseInsensitiveDictionary( $headers ),
			'body'     => is_string( $body ) ? $body : wp_json_encode( $body ),
			'response' => array( 'code' => $status, 'message' => '' ),
			'cookies'  => array(),
			'filename' => null,
		);
	}

	/** A chat-completions response wrapping $content. */
	public static function completion( string $content, string $finish = 'stop', ?float $cost = 0.0012 ): array {
		$usage = array( 'prompt_tokens' => 1500, 'completion_tokens' => 600 );
		if ( null !== $cost ) {
			$usage['cost'] = $cost;
		}
		return array(
			200,
			array(
				'id'      => 'gen-test-123',
				'model'   => 'test/model',
				'choices' => array( array( 'message' => array( 'content' => $content ), 'finish_reason' => $finish ) ),
				'usage'   => $usage,
			),
		);
	}
}
