<?php
namespace GeoInspector\Tests\Unit;

use GeoInspector\Security\EndpointPolicy;
use GeoInspector\Storage\Settings;
use PHPUnit\Framework\TestCase;

final class EndpointPolicyTest extends TestCase {

	private $saved;

	protected function setUp(): void {
		$this->saved = get_option( Settings::OPTION, null );
	}

	private function policy( array $dns, array $settings = array() ): EndpointPolicy {
		update_option( Settings::OPTION, array_merge( Settings::defaults(), $settings ), false );
		return new EndpointPolicy( new Settings(), static fn( $host ) => $dns[ $host ] ?? array() );
	}

	protected function tearDown(): void {
		null === $this->saved ? delete_option( Settings::OPTION ) : update_option( Settings::OPTION, $this->saved, false );
	}

	public function test_public_https_allowed(): void {
		$r = $this->policy( array( 'llm.example.com' => array( '93.184.216.34' ) ) )->validate( 'https://llm.example.com/v1' );
		$this->assertIsArray( $r );
		$this->assertSame( '93.184.216.34', $r['ip'] );
	}

	#[\PHPUnit\Framework\Attributes\DataProvider( 'blocked_urls' )]
	public function test_blocked( string $url, array $dns ): void {
		$this->assertInstanceOf( \WP_Error::class, $this->policy( $dns )->validate( $url ) );
	}

	public static function blocked_urls(): array {
		return array(
			'loopback literal'       => array( 'https://127.0.0.1/v1', array() ),
			'private literal'        => array( 'https://10.0.0.5/v1', array() ),
			'metadata ip'            => array( 'https://169.254.169.254/latest', array() ),
			'ipv6 loopback'          => array( 'https://[::1]/v1', array() ),
			'ipv4-mapped ipv6'       => array( 'https://[::ffff:10.0.0.1]/v1', array() ),
			'cgnat'                  => array( 'https://100.64.1.1/v1', array() ),
			'dns to private'         => array( 'https://evil.example.com/v1', array( 'evil.example.com' => array( '192.168.1.10' ) ) ),
			'mixed dns (rebinding)'  => array( 'https://mix.example.com/v1', array( 'mix.example.com' => array( '93.184.216.34', '127.0.0.1' ) ) ),
			'plain http remote'      => array( 'http://llm.example.com/v1', array( 'llm.example.com' => array( '93.184.216.34' ) ) ),
			'credentials in url'     => array( 'https://user:pass@llm.example.com/v1', array( 'llm.example.com' => array( '93.184.216.34' ) ) ),
			'query string'           => array( 'https://llm.example.com/v1?x=1', array( 'llm.example.com' => array( '93.184.216.34' ) ) ),
			'unresolvable'           => array( 'https://nope.invalid/v1', array() ),
			'ftp scheme'             => array( 'ftp://llm.example.com/v1', array() ),
		);
	}

	public function test_allowlisted_local_requires_toggle(): void {
		$dns = array( 'localhost' => array( '127.0.0.1' ) );
		$this->assertInstanceOf( \WP_Error::class, $this->policy( $dns, array( 'local_endpoint_allowlist' => 'localhost:11434' ) )->validate( 'http://localhost:11434/v1' ) );
		$ok = $this->policy( $dns, array( 'allow_local_endpoints' => true, 'local_endpoint_allowlist' => 'localhost:11434' ) )->validate( 'http://localhost:11434/v1' );
		$this->assertIsArray( $ok );
		$this->assertTrue( $ok['local'] );
		// Different port on the same host is still blocked.
		$this->assertInstanceOf( \WP_Error::class, $this->policy( $dns, array( 'allow_local_endpoints' => true, 'local_endpoint_allowlist' => 'localhost:11434' ) )->validate( 'http://localhost:8080/v1' ) );
	}
}
