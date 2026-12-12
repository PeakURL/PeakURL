<?php
/**
 * Installation proof, remote assignment recovery and validation.
 *
 * @package PeakURL\Tests\Integration\License
 */
declare(strict_types=1);

namespace PeakURL\Tests\Integration\License;

use PeakURL\Api\SettingsApi;
use PeakURL\Core\Config\Configuration;
use PeakURL\Core\Config\Constants;
use PeakURL\Core\Errors\ApiException;
use PeakURL\Services\Crypto;
use PeakURL\Services\Database\Connection;
use PeakURL\Services\Database\PeakURL_DB;
use PeakURL\Services\License\Client;
use PeakURL\Services\License\Registration;
use PeakURL\Utils\Date;
use PeakURL\Utils\Str;
use PHPUnit\Framework\TestCase;

class RegistrationTest extends TestCase {

	private const KEY = 'PeakURL-ABCDE-ABCDE-ABCDE-ABCDE-ABCDE-12345';

	private Registration $license;
	private SettingsApi $settings;
	private Client $client;
	private Crypto $crypto;
	private \PDO $pdo;
	private string $table;
	private string $identity;
	private array $active;

	protected function setUp(): void {
		$config                         = Configuration::get_current();
		$source                         = $config[ Constants::DB_PREFIX ] . 'settings';
		$config[ Constants::DB_PREFIX ] = 'license_' . bin2hex( random_bytes( 4 ) ) . '_';
		$config[ Constants::SITE_URL ]  = 'https://links.example.test/short/';
		$db                             = new PeakURL_DB( new Connection( $config ) );
		$this->table                    = $config[ Constants::DB_PREFIX ] . 'settings';
		$this->pdo                      = $db->get_connection();
		$this->pdo->exec( "CREATE TABLE `{$this->table}` LIKE `{$source}`" );

		$this->client   = $this->createMock( Client::class );
		$this->crypto   = new Crypto( $config );
		$this->settings = new SettingsApi( $db );
		$this->identity = Str::uuid();
		$this->settings->update_option( 'installation_id', $this->identity, Date::now(), false );
		$this->license = new Registration( $db, $config, $this->client );
		$this->active  = array(
			'state'        => 'active',
			'activationId' => Str::uuid(),
			'hostname'     => 'links.example.test',
			'maskedKey'    => 'PeakURL-*****-12345',
			'lastSeenAt'   => gmdate( DATE_ATOM ),
		);
	}

	protected function tearDown(): void {
		$this->pdo->exec( "DROP TABLE `{$this->table}`" );
	}

	private function stored(): array {
		return json_decode( $this->settings->get_option( 'license_activation' ), true, flags: JSON_THROW_ON_ERROR );
	}

	public function test_interrupted_activation_reuses_durable_proof_and_existing_uuid(): void {
		$first = null;
		$this->client->expects( $this->exactly( 2 ) )->method( 'post' )->willReturnCallback(
			function ( $path, $credential, $body ) use ( &$first ) {
				$this->assertSame( 'activate', $path );
				$this->assertSame( self::KEY, $body['licenseKey'] );
				$this->assertSame( $this->identity, $body['installationId'] );
				$this->assertSame( 'links.example.test', $body['hostname'] );
				$this->assertMatchesRegularExpression( '/^[0-9a-f]{64}$/D', $credential );
				$ciphertext = $this->stored()['credential'];
				$this->assertStringStartsWith( 'enc:v1:', $ciphertext );
				$this->assertSame( $credential, $this->crypto->decrypt( $ciphertext ) );
				if ( null === $first ) {
					$first = $credential;
					throw Client::unavailable();
				}
				$this->assertSame( $first, $credential );
				return $this->active;
			}
		);
		try {
			$this->license->activate( ' PeakURL-abcde-abcde-abcde-abcde-abcde-I2345 ' );
			$this->fail( 'Expected a lost response.' );
		} catch ( ApiException $error ) {
			$this->assertSame( 503, $error->get_status() );
		}
		$this->assertFalse( $this->license->status()['registered'] );
		$this->license->activate( self::KEY );
		$this->license->activate( self::KEY );
		$this->assertSame( 'PeakURL-*****-12345', $this->license->status()['maskedKey'] );
		$this->assertStringNotContainsString( self::KEY, json_encode( $this->stored() ) );
		$this->assertArrayNotHasKey( 'credential', $this->license->status() );
		$this->assertArrayNotHasKey( 'activationId', $this->license->status() );
	}

	public function test_activation_rejects_a_different_prefix_or_missing_group_separators(): void {
		$this->client->expects( $this->never() )->method( 'post' );
		$invalid_keys = array( strtoupper( self::KEY ), 'PeakURL-' . str_repeat( 'ABCDE', 6 ) );
		foreach ( $invalid_keys as $key ) {
			try {
				$this->license->activate( $key );
				$this->fail( 'Expected key validation to fail.' );
			} catch ( ApiException $error ) {
				$this->assertSame( 422, $error->get_status() );
			}
		}
	}

	public function test_validation_syncs_a_replaced_key_without_reactivation(): void {
		$replacement = array_merge( $this->active, array( 'maskedKey' => 'PeakURL-*****-ABCDE' ) );
		$this->client->expects( $this->exactly( 2 ) )->method( 'post' )->willReturn( $this->active, $replacement );
		$this->license->activate( self::KEY );
		$before = $this->stored();
		$this->license->validate();
		$after = $this->stored();
		$this->assertSame( $replacement['maskedKey'], $this->license->status()['maskedKey'] );
		$this->assertSame( $this->identity, $this->settings->get_option( 'installation_id' ) );
		foreach ( array( 'activationId', 'activatedAt', 'credential' ) as $field ) {
			$this->assertSame( $before[ $field ], $after[ $field ] );
		}
	}

	public function test_transient_and_malformed_responses_preserve_the_assignment(): void {
		$attempt = 0;
		$this->client->expects( $this->exactly( 7 ) )->method( 'post' )->willReturnCallback(
			function () use ( &$attempt ) {
				return match ( ++$attempt ) {
					1 => $this->active,
					2 => array(
						'state'  => 'inactive',
						'reason' => 'unknown',
					),
					3 => array_merge( $this->active, array( 'activationId' => Str::uuid() ) ),
					4 => array_merge( $this->active, array( 'maskedKey' => self::KEY ) ),
					5 => array_merge( $this->active, array( 'maskedKey' => strtoupper( $this->active['maskedKey'] ) ) ),
					6 => throw Client::unavailable(),
					7 => throw Client::rate_limited( 120 ),
				};
			}
		);
		$this->license->activate( self::KEY );
		$status = $this->license->status();
		foreach ( array( 503, 503, 503, 503, 503, 429, 429 ) as $expected ) {
			try {
				$this->license->validate();
				$this->fail( 'Expected validation to fail.' );
			} catch ( ApiException $error ) {
				$this->assertSame( $expected, $error->get_status() );
				$this->assertSame( $status, $this->license->status() );
			}
		}
	}

	public function test_official_actions_require_current_confirmation(): void {
		try {
			$this->license->authorize();
			$this->fail( 'An unregistered installation must be denied.' );
		} catch ( ApiException $error ) {
			$this->assertSame( 403, $error->get_status() );
		}

		$calls = 0;
		$this->client->expects( $this->exactly( 4 ) )->method( 'post' )->willReturnCallback(
			function ( $path ) use ( &$calls ) {
				$this->assertSame( 0 === $calls ? 'activate' : 'authorize', $path );
				return match ( ++$calls ) {
					1, 2 => $this->active,
					3 => throw Client::unavailable(),
					4 => array(
						'state'  => 'inactive',
						'reason' => 'revoked',
					),
				};
			}
		);
		$this->license->activate( self::KEY );
		$this->license->authorize();
		foreach ( array( 503, 403 ) as $status ) {
			try {
				$this->license->authorize();
				$this->fail( 'The protected action must be denied.' );
			} catch ( ApiException $error ) {
				$this->assertSame( $status, $error->get_status() );
				$this->assertSame( 503 === $status, $this->license->status()['registered'] );
			}
		}
	}

	public function test_hostname_change_revocation_and_credential_rotation(): void {
		$attempt = 0;
		$first   = '';
		$this->client->expects( $this->exactly( 5 ) )->method( 'post' )->willReturnCallback(
			function ( $path, $credential, $body ) use ( &$attempt, &$first ) {
				switch ( ++$attempt ) {
					case 1:
						$first = $credential;
						return $this->active;
					case 2:
						$this->assertSame( 'validate', $path );
						$this->assertSame( 'moved.example.test', $body['hostname'] );
						$this->assertSame( $first, $credential );
						return array_merge( $this->active, array( 'hostname' => $body['hostname'] ) );
					case 3:
						return array(
							'state'  => 'inactive',
							'reason' => 'revoked',
						);
					case 4:
						$this->assertNotSame( $first, $credential );
						$this->assertSame( $this->identity, $body['installationId'] );
						return $this->active;
					default:
						$this->assertSame( 'activations/' . $this->active['activationId'] . '/deactivate', $path );
						return array();
				}
			}
		);
		$this->license->activate( self::KEY );
		$this->settings->update_option( 'site_url', 'https://moved.example.test/links', Date::now() );
		$this->license->validate();
		$this->assertSame( 'moved.example.test', $this->license->status()['hostname'] );
		$this->license->validate();
		$this->assertSame( array( 'reason' => 'revoked' ), $this->stored() );
		$this->license->activate( self::KEY );
		$this->license->deactivate();
		$this->assertSame( array( 'reason' => 'deactivated' ), $this->stored() );
	}
}
