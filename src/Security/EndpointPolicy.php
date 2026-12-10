<?php
/**
 * SSRF policy for administrator-configured OpenAI-compatible endpoints.
 *
 * - https only for remote hosts; http allowed only for allowlisted local endpoints
 * - no credentials in URL, no fragments/queries in the base URL
 * - every resolved address must be public unless host:port is explicitly allowlisted
 * - the resolved IP is pinned for the actual request (defeats DNS rebinding)
 * - redirects are never followed, so credentials can't leak to another host
 *
 * @package GeoInspector
 */

namespace GeoInspector\Security;

use GeoInspector\Storage\Settings;

defined( 'ABSPATH' ) || exit;

final class EndpointPolicy {

	/** @var callable|null Test seam: fn(string $host): string[] */
	private $resolver;

	public function __construct( private Settings $settings, ?callable $resolver = null ) {
		$this->resolver = $resolver;
	}

	/**
	 * Validate a base URL. Returns the pinning target on success.
	 *
	 * @return array{scheme:string,host:string,port:int,ip:string,local:bool}|\WP_Error
	 */
	public function validate( string $url ): array|\WP_Error {
		$parts = wp_parse_url( $url );
		if ( ! is_array( $parts ) || empty( $parts['scheme'] ) || empty( $parts['host'] ) ) {
			return $this->error( __( 'The endpoint URL is not valid.', 'geo-inspector' ) );
		}
		$scheme = strtolower( $parts['scheme'] );
		if ( ! in_array( $scheme, array( 'https', 'http' ), true ) ) {
			return $this->error( __( 'Only https:// endpoints are supported.', 'geo-inspector' ) );
		}
		if ( isset( $parts['user'] ) || isset( $parts['pass'] ) || isset( $parts['query'] ) || isset( $parts['fragment'] ) ) {
			return $this->error( __( 'The endpoint URL must not contain credentials, a query string or a fragment.', 'geo-inspector' ) );
		}
		$host = strtolower( trim( $parts['host'], '[]' ) );
		$port = (int) ( $parts['port'] ?? ( 'https' === $scheme ? 443 : 80 ) );
		if ( $port < 1 || $port > 65535 ) {
			return $this->error( __( 'Invalid port.', 'geo-inspector' ) );
		}

		$allow_key   = ( str_contains( $host, ':' ) ? '[' . $host . ']' : $host ) . ':' . $port;
		$allowlisted = in_array( $allow_key, $this->settings->local_allowlist(), true );

		$ips = filter_var( $host, FILTER_VALIDATE_IP ) ? array( $host ) : $this->resolve( $host );
		if ( empty( $ips ) ) {
			return $this->error( __( 'The endpoint host could not be resolved.', 'geo-inspector' ) );
		}

		$all_public = true;
		foreach ( $ips as $ip ) {
			if ( ! self::is_public_ip( $ip ) ) {
				$all_public = false;
			}
		}

		if ( ! $all_public && ! $allowlisted ) {
			return $this->error(
				sprintf(
					/* translators: %s: host:port */
					__( '%s resolves to a private, loopback or reserved address. Local endpoints must be explicitly enabled and allowlisted by an administrator.', 'geo-inspector' ),
					$allow_key
				)
			);
		}
		if ( 'http' === $scheme && ! $allowlisted ) {
			return $this->error( __( 'Remote endpoints must use https://. Plain http is only allowed for allowlisted local endpoints.', 'geo-inspector' ) );
		}

		return array(
			'scheme' => $scheme,
			'host'   => $host,
			'port'   => $port,
			'ip'     => $ips[0],
			'local'  => ! $all_public,
		);
	}

	public static function is_public_ip( string $ip ): bool {
		if ( ! filter_var( $ip, FILTER_VALIDATE_IP ) ) {
			return false;
		}
		// IPv4-mapped IPv6 (::ffff:10.0.0.1) must be judged as its IPv4 address.
		if ( preg_match( '/^::ffff:(\d+\.\d+\.\d+\.\d+)$/i', $ip, $m ) ) {
			$ip = $m[1];
		}
		if ( ! filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE ) ) {
			return false;
		}
		// Ranges PHP's flags miss: CGNAT, benchmarking, 0/8, IPv6 ULA/link-local/NAT64.
		$blocked = array( '100.64.0.0/10', '198.18.0.0/15', '0.0.0.0/8', '192.0.0.0/24', 'fc00::/7', 'fe80::/10', '64:ff9b::/96' );
		foreach ( $blocked as $cidr ) {
			if ( self::in_cidr( $ip, $cidr ) ) {
				return false;
			}
		}
		return true;
	}

	private static function in_cidr( string $ip, string $cidr ): bool {
		[ $net, $bits ] = explode( '/', $cidr );
		$ip_bin  = inet_pton( $ip );
		$net_bin = inet_pton( $net );
		if ( false === $ip_bin || false === $net_bin || strlen( $ip_bin ) !== strlen( $net_bin ) ) {
			return false;
		}
		$bits  = (int) $bits;
		$bytes = intdiv( $bits, 8 );
		if ( substr( $ip_bin, 0, $bytes ) !== substr( $net_bin, 0, $bytes ) ) {
			return false;
		}
		$rem = $bits % 8;
		if ( 0 === $rem ) {
			return true;
		}
		$mask = chr( ( 0xff << ( 8 - $rem ) ) & 0xff );
		return ( $ip_bin[ $bytes ] & $mask ) === ( $net_bin[ $bytes ] & $mask );
	}

	/** @return string[] */
	private function resolve( string $host ): array {
		if ( $this->resolver ) {
			return ( $this->resolver )( $host );
		}
		$ips = gethostbynamel( $host ) ?: array();
		$v6  = @dns_get_record( $host, DNS_AAAA ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- returns false on failure.
		if ( is_array( $v6 ) ) {
			foreach ( $v6 as $rec ) {
				if ( ! empty( $rec['ipv6'] ) ) {
					$ips[] = $rec['ipv6'];
				}
			}
		}
		return array_values( array_unique( $ips ) );
	}

	/**
	 * Pin host:port to the validated IP for requests made inside $fn (cURL transport).
	 *
	 * @template T
	 * @param array{host:string,port:int,ip:string} $target
	 * @param callable():T $fn
	 * @return T
	 */
	public static function with_pinned_ip( array $target, callable $fn ): mixed {
		if ( filter_var( $target['host'], FILTER_VALIDATE_IP ) ) {
			return $fn();
		}
		$ip     = str_contains( $target['ip'], ':' ) ? '[' . $target['ip'] . ']' : $target['ip'];
		$pin    = static function ( $handle ) use ( $target, $ip ): void {
			curl_setopt( $handle, CURLOPT_RESOLVE, array( $target['host'] . ':' . $target['port'] . ':' . $ip ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_setopt
		};
		add_action( 'http_api_curl', $pin );
		try {
			return $fn();
		} finally {
			remove_action( 'http_api_curl', $pin );
		}
	}

	private function error( string $message ): \WP_Error {
		return new \WP_Error( 'geo_inspector_endpoint_blocked', $message );
	}
}
