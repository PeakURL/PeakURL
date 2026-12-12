<?php
/**
 * PeakURL installation registration.
 *
 * @package PeakURL\Services\License
 */

declare(strict_types=1);

namespace PeakURL\Services\License;

use PeakURL\Api\SettingsApi;
use PeakURL\Core\Config\Constants;
use PeakURL\Core\Errors\ApiException;
use PeakURL\Services\Crypto;
use PeakURL\Services\Database\PeakURL_DB;
use PeakURL\Utils\Date;
use PeakURL\Utils\Str;

if ( ! defined( 'ABSPATH' ) ) {
	exit( 'Direct access forbidden.' );
}

class Registration {

	private const OPTION     = 'license_activation';
	private const UUID       = '/^[a-f0-9]{8}-(?:[a-f0-9]{4}-){3}[a-f0-9]{12}$/D';
	private const KEY_PREFIX = 'PeakURL-';
	private const KEY_GROUP  = '[0-9A-HJKMNP-TV-Z]{5}';

	private SettingsApi $settings;
	private Crypto $crypto;

	public function __construct( private PeakURL_DB $db, private array $config, private Client $client = new Client() ) {
		$this->settings = new SettingsApi( $db );
		$this->crypto   = new Crypto( $config );
	}

	private function assignment(): array {
		$value = $this->settings->get_option( self::OPTION );
		if ( null === $value ) {
			return array();
		}
		$data = json_decode( $value, true );
		if ( ! is_array( $data ) ||
			( isset( $data['activationId'] ) && ( ! is_string( $data['activationId'] ) || ! preg_match( self::UUID, $data['activationId'] ) || empty( $data['credential'] ) ) ) ||
			( isset( $data['credential'] ) && ( ! is_string( $data['credential'] ) || ! str_starts_with( $data['credential'], 'enc:v1:' ) ) ) ) {
			throw new ApiException( __( 'Restore the installation registration from a backup.', 'peakurl' ), 500 );
		}
		return $data;
	}

	private function save( array $assignment ): void {
		if ( ! $this->settings->table_exists() ) {
			throw new ApiException( __( 'Restore the installation registration from a backup.', 'peakurl' ), 500 );
		}
		$this->settings->update_option( self::OPTION, json_encode( $assignment, JSON_THROW_ON_ERROR ), Date::now(), false );
	}

	/** Dashboard fields visible to the installation administrator. */
	public function status(): array {
		$assignment = $this->assignment();
		return array(
			'registered'  => isset( $assignment['activationId'] ),
			'maskedKey'   => $assignment['maskedKey'] ?? null,
			'hostname'    => $assignment['hostname'] ?? null,
			'activatedAt' => $assignment['activatedAt'] ?? null,
			'validatedAt' => $assignment['validatedAt'] ?? null,
			'reason'      => $assignment['reason'] ?? null,
		);
	}

	/** Serialize the remote operation and its durable local result across all containers. */
	private function with_assignment( callable $operation ): void {
		$scope = $this->config[ Constants::DB_DATABASE ] . ':' . ( $this->config[ Constants::DB_PREFIX ] ?? '' );
		$lock  = array( 'name' => 'peakurl_license_' . substr( hash( 'sha256', $scope ), 0, 40 ) );
		if ( '1' !== (string) $this->db->get_var( 'SELECT GET_LOCK(:name, 5)', $lock ) ) {
			throw Client::unavailable();
		}
		try {
			$assignment = $this->assignment();
			$remaining  = ( $assignment['retryAt'] ?? 0 ) - time();
			if ( $remaining > 0 ) {
				throw Client::rate_limited( $remaining );
			}
			$operation( $assignment );
		} finally {
			$this->db->get_var( 'SELECT RELEASE_LOCK(:name)', $lock );
		}
	}

	private function hostname(): ?string {
		$url  = $this->settings->get_option( 'site_url' ) ?? ( $this->config[ Constants::SITE_URL ] ?? '' );
		$host = parse_url( $url, PHP_URL_HOST );
		$host = strtolower( trim( (string) $host, '[].' ) );
		if ( function_exists( 'idn_to_ascii' ) && preg_match( '/[^[:ascii:]]/', $host ) ) {
			$host = (string) idn_to_ascii( $host );
		}
		return filter_var( $host, FILTER_VALIDATE_IP ) || filter_var( $host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME ) ? $host : null;
	}

	private function request( array $assignment, string $path, #[\SensitiveParameter] array $payload ): array {
		try {
			$credential = $this->crypto->decrypt( $assignment['credential'] );
		} catch ( \RuntimeException $error ) {
			throw new ApiException( __( 'Restore the installation registration from a backup.', 'peakurl' ), 500 );
		}

		try {
			return $this->client->post( $path, $credential, $payload );
		} catch ( ApiException $error ) {
			if ( 429 === $error->get_status() ) {
				$assignment['retryAt'] = time() + $error->get_data()['retryAfter'];
				$this->save( $assignment );
			}
			throw $error;
		}
	}

	private function confirm_active( array $assignment, array $data ): void {
		if ( 'active' !== ( $data['state'] ?? null ) || ! is_string( $data['activationId'] ?? null ) ||
			! preg_match( self::UUID, $data['activationId'] ) ||
			( isset( $assignment['activationId'] ) && $assignment['activationId'] !== $data['activationId'] ) ||
			! is_string( $data['maskedKey'] ?? null ) || ! preg_match( '/^' . self::KEY_PREFIX . '\*{5}-' . self::KEY_GROUP . '$/D', $data['maskedKey'] ) ||
			! array_key_exists( 'hostname', $data ) || ( null !== $data['hostname'] && ! is_string( $data['hostname'] ) ) ||
			! is_string( $data['lastSeenAt'] ?? null ) || ! preg_match( '/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d(?:\.\d+)?(?:Z|[+-]\d\d:\d\d)$/D', $data['lastSeenAt'] ) || false === strtotime( $data['lastSeenAt'] ) ) {
			throw Client::unavailable();
		}
		$now                         = gmdate( DATE_ATOM );
		$assignment['activationId']  = $data['activationId'];
		$assignment['hostname']      = $data['hostname'];
		$assignment['maskedKey']     = $data['maskedKey'];
		$assignment['activatedAt'] ??= $now;
		$assignment['validatedAt']   = $now;
		unset( $assignment['retryAt'], $assignment['reason'] );
		$this->save( $assignment );
	}

	public function activate( #[\SensitiveParameter] string $key ): void {
		$this->with_assignment(
			function ( array $assignment ) use ( $key ): void {
				if ( isset( $assignment['activationId'] ) ) {
					return;
				}
				$key     = strlen( $key ) <= 128 ? ( preg_replace( '/[\s\x{FEFF}]+/u', '', $key ) ?? '' ) : '';
				$payload = str_starts_with( $key, self::KEY_PREFIX )
					? strtr( strtoupper( substr( $key, strlen( self::KEY_PREFIX ) ) ), 'OIL', '011' )
					: '';
				if ( ! preg_match( '/^' . self::KEY_GROUP . '(?:-' . self::KEY_GROUP . '){5}$/D', $payload ) ) {
					throw new ApiException( __( 'Enter your PeakURL license key.', 'peakurl' ), 422 );
				}
				$identity = $this->settings->get_option( 'installation_id' );
				if ( null === $identity ) {
					$identity = Str::uuid();
					$this->settings->update_option( 'installation_id', $identity, Date::now(), false );
				}
				if ( empty( $assignment['credential'] ) ) {
					$assignment['credential'] = $this->crypto->encrypt( Crypto::generate_key() );
					$this->save( $assignment );
				}
				$data = $this->request(
					$assignment,
					'activate',
					array(
						'licenseKey'     => self::KEY_PREFIX . $payload,
						'installationId' => $identity,
						'hostname'       => $this->hostname(),
					)
				);
				$this->confirm_active( $assignment, $data );
			}
		);
	}

	public function is_registered(): bool {
		try {
			return isset( $this->assignment()['activationId'] );
		} catch ( ApiException ) {
			return false;
		}
	}

	public function require_registration(): void {
		if ( ! $this->is_registered() ) {
			throw self::registration_required();
		}
	}

	private static function registration_required(): ApiException {
		return new ApiException( __( 'Registration is required for this action. An administrator can register under Settings → License.', 'peakurl' ), 403, array( 'code' => 'registration_required' ) );
	}

	public function authorize(): void {
		$this->check_assignment( true );
	}

	public function validate(): void {
		$this->check_assignment( false );
	}

	private function check_assignment( bool $authorize ): void {
		$this->with_assignment(
			function ( array $assignment ) use ( $authorize ): void {
				if ( empty( $assignment['activationId'] ) ) {
					if ( $authorize ) {
						throw self::registration_required();
					}
					return;
				}
				$data = $this->request(
					$assignment,
					$authorize ? 'authorize' : 'validate',
					array(
						'activationId' => $assignment['activationId'],
						'hostname'     => $this->hostname(),
					)
				);
				if ( 'inactive' === ( $data['state'] ?? null ) && in_array( $data['reason'] ?? null, array( 'revoked', 'deactivated' ), true ) ) {
					$this->save( array( 'reason' => $data['reason'] ) );
					if ( $authorize ) {
						throw self::registration_required();
					}
					return;
				}
				$this->confirm_active( $assignment, $data );
			}
		);
	}

	public function deactivate(): void {
		$this->with_assignment(
			function ( array $assignment ): void {
				if ( empty( $assignment['activationId'] ) ) {
					return;
				}
				$result = $this->request( $assignment, 'activations/' . $assignment['activationId'] . '/deactivate', array() );
				if ( array() !== $result ) {
					throw Client::unavailable();
				}
				$this->save( array( 'reason' => 'deactivated' ) );
			}
		);
	}
}
