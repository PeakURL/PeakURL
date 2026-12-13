<?php
/**
 * Dashboard updater service.
 *
 * @package PeakURL\Services\Update
 * @since 1.0.14
 */

declare(strict_types=1);

namespace PeakURL\Services\Update;

use PeakURL\Api\SettingsApi;
use PeakURL\Services\Database\Schema;
use PeakURL\Utils\Date;
use PeakURL\Services\Database\PeakURL_DB;

// If this file is called directly, abort.
if ( ! defined( 'ABSPATH' ) ) {
	exit( 'Direct access forbidden.' );
}

/**
 * Manager — self-hosted dashboard updater facade.
 *
 * Keeps the public updater API stable while the heavy lifting lives in
 * focused helpers under `server/services/update/`.
 *
 * @since 1.0.14
 */
class Manager {

	/**
	 * Shared updater context helper.
	 *
	 * @var Context
	 * @since 1.0.14
	 */
	private Context $context;

	/**
	 * Shared updater manifest helper.
	 *
	 * @var Manifest
	 * @since 1.0.14
	 */
	private Manifest $manifest;

	/**
	 * Shared updater status helper.
	 *
	 * @var Status
	 * @since 1.0.14
	 */
	private Status $status;

	/**
	 * Shared updater workspace helper.
	 *
	 * @var Workspace
	 * @since 1.0.14
	 */
	private Workspace $workspace;

	/**
	 * Shared updater installer helper.
	 *
	 * @var Installer
	 * @since 1.0.14
	 */
	private Installer $installer;

	/**
	 * Create a new dashboard updater service.
	 *
	 * @param array<string, mixed> $config       Shared runtime configuration.
	 * @param SettingsApi          $settings_api Settings API instance.
	 * @param PeakURL_DB           $db           Shared database wrapper.
	 * @param Schema               $schema       Database schema service.
	 * @param Client|null          $client       Optional HTTP client override.
	 * @since 1.0.14
	 * @since 1.7.0 Added $settings_api and $db dependencies.
	 * @since 1.7.1 Added $client dependency.
	 */
	public function __construct(
		array $config,
		private readonly SettingsApi $settings_api,
		private readonly PeakURL_DB $db,
		private readonly Schema $schema,
		?Client $client = null
	) {
		$filesystem      = new Filesystem();
		$this->context   = new Context( $config, $filesystem );
		$client          = $client ?? new Client( $this->context );
		$metadata        = new Metadata( $this->context, $settings_api, $db );
		$this->manifest  = new Manifest( $this->context, $client, $metadata );
		$this->workspace = new Workspace( $this->context, $filesystem );
		$this->status    = new Status(
			$this->context,
			$this->manifest,
			$this->workspace,
		);
		$this->installer = new Installer(
			$this->context,
			$filesystem,
			$client,
			$this->workspace,
			new ReleaseFiles( $this->context, $filesystem ),
		);
	}

	/**
	 * Get the resolved update manifest URL from config.
	 *
	 * @return string
	 * @since 1.0.14
	 */
	public function get_manifest_url(): string {
		return $this->manifest->get_manifest_url();
	}

	/**
	 * Get the currently installed PeakURL version string.
	 *
	 * @return string
	 * @since 1.0.14
	 */
	public function get_current_version(): string {
		return $this->context->get_current_version();
	}

	/**
	 * Check whether the cached manifest is still fresh.
	 *
	 * @param string|null $last_checked_at ISO/MySQL datetime of last check.
	 * @return bool
	 * @since 1.0.14
	 */
	public function is_cache_fresh( ?string $last_checked_at ): bool {
		return $this->manifest->is_cache_fresh( $last_checked_at );
	}

	/**
	 * Fetch and normalize the remote update manifest.
	 *
	 * @return array<string, string>
	 * @since 1.0.14
	 */
	public function fetch_manifest(): array {
		return $this->manifest->fetch_manifest();
	}

	/**
	 * Build the full update status payload for the dashboard API.
	 *
	 * @param array<string, string>|null $manifest        Cached or fetched manifest.
	 * @param string|null                $last_checked_at When the manifest was last fetched.
	 * @param string|null                $last_error      Last update error message.
	 * @return array<string, mixed>
	 * @since 1.0.14
	 */
	public function get_status(
		?array $manifest,
		?string $last_checked_at,
		?string $last_error
	): array {
		return $this->status->get_status(
			$manifest,
			$last_checked_at,
			$last_error,
		);
	}

	/**
	 * Check an official offer against the running installation.
	 *
	 * @param array<string,string> $manifest Freshly fetched release.
	 */
	private function can_auto_update( array $manifest ): bool {
		$status  = $this->get_status( $manifest, null, null );
		$version = $status['latestVersion'];
		$current = $status['currentVersion'];
		if ( 'enabled' !== $status['automaticUpdates'] || ! $status['updateAvailable'] || ! $status['canApply'] || $status['isLocked']
			|| 'peakurl' !== $status['product'] || 'latest' !== $status['channel']
			|| ! preg_match( '/^\d+\.\d+\.\d+$/D', $version ) || ! preg_match( '/^\d+\.\d+\.\d+$/D', $current )
			|| strtok( $version, '.' ) !== strtok( $current, '.' )
			|| "https://releases.peakurl.org/package/peakurl-{$version}.zip" !== $status['packageUrl']
		) {
			return false;
		}

		$server  = (string) $this->db->get_connection()->getAttribute( \PDO::ATTR_SERVER_VERSION );
		$minimum = str_contains( strtolower( $server ), 'mariadb' ) ? $status['minimumMariaDb'] : $status['minimumMysql'];
		return preg_match( '/^(?:5\.5\.5-)?(\d+\.\d+\.\d+)/', $server, $matches )
			&& ( '' === $minimum || version_compare( $matches[1], $minimum, '>=' ) )
			&& $this->schema->is_current();
	}

	/**
	 * Install a freshly checked release and verify it before removing the backup.
	 *
	 * @param array<string,string> $manifest Fresh release manifest.
	 * @param bool                 $automatic Whether the scheduled check initiated the installation.
	 * @return array<string,string>|null Null when manual installation is required.
	 * @throws \Throwable If verification or installation fails.
	 */
	public function apply_update( array $manifest, bool $automatic = false ): ?array {
		if ( $automatic && ! $this->can_auto_update( $manifest ) ) {
			return null;
		}

		$settings = $this->settings_api;
		$version  = $manifest['version'];
		if ( $automatic ) {
			$last = json_decode( (string) $settings->get_option( 'update_automatic_result' ), true );
			if ( ( $last['version'] ?? null ) === $version ) {
				return null;
			}
		}

		$previous = false; // No version to restore until the locked installer reaches verification.
		try {
			$result = $this->installer->apply(
				$manifest,
				function ( string $target ) use ( $settings, &$previous ): void {
					$this->schema->repair_schema();
					if ( ! $this->schema->is_current() ) {
						throw new \RuntimeException( __( 'PeakURL could not complete the database schema upgrade.', 'peakurl' ) );
					}
					$previous = $settings->get_option( 'installed_version' );
					$settings->update_option( 'installed_version', $target, Date::now(), false );
				},
				$automatic
			);
		} catch ( \Throwable $exception ) {
			if ( false !== $previous && $settings->get_option( 'installed_version' ) === $version ) {
				if ( null === $previous ) {
					$settings->delete_option( 'installed_version' );
				} elseif ( $previous !== $version ) {
					$settings->update_option( 'installed_version', $previous, Date::now(), false );
				}
			}
			if ( $automatic ) {
				$this->record_automatic_result( $version, 'failed' );
			}
			throw $exception;
		}

		if ( $automatic ) {
			$this->record_automatic_result( $version, null === $result ? 'manual' : 'success' );
		} else {
			$settings->delete_option( 'update_automatic_result' );
		}
		if ( null !== $result ) {
			$settings->update_option( 'update_last_applied_at', Date::now(), Date::now(), false );
		}
		return $result;
	}

	/**
	 * Save one result for both retry protection and the dashboard notice.
	 *
	 * @param string $version Target release.
	 * @param string $status  Installation outcome.
	 */
	private function record_automatic_result( string $version, string $status ): void {
		$this->settings_api->update_option(
			'update_automatic_result',
			peakurl_json_encode(
				array(
					'version' => $version,
					'status'  => $status,
				)
			),
			Date::now(),
			false
		);
	}
}
