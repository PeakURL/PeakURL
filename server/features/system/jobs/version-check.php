<?php
/**
 * Version check background job.
 *
 * @package PeakURL\Features\System\Jobs
 * @since 1.7.0
 */

declare(strict_types=1);

namespace PeakURL\Features\System\Jobs;

use PeakURL\Api\SettingsApi;
use PeakURL\Core\Scheduler\ExecutionContext;
use PeakURL\Core\Scheduler\ExecutionResult;
use PeakURL\Core\Scheduler\JobHandlerInterface;
use PeakURL\Services\Update\Manager as UpdateManager;
use PeakURL\Utils\Date;

// If this file is called directly, abort.
if ( ! defined( 'ABSPATH' ) ) {
	exit( 'Direct access forbidden.' );
}

/**
 * VersionCheckJob — checks for newer PeakURL releases and caches the status.
 *
 * Scheduled checks also install eligible releases when automatic updates are enabled.
 * Manual checks only refresh the cached status.
 *
 * @since 1.7.0
 */
class VersionCheckJob implements JobHandlerInterface {

	/**
	 * Settings API.
	 *
	 * @var SettingsApi
	 * @since 1.7.0
	 */
	private SettingsApi $settings_api;

	/**
	 * Updater manager.
	 *
	 * @var UpdateManager
	 * @since 1.7.0
	 */
	private UpdateManager $update_manager;

	/**
	 * Create a new version check job.
	 *
	 * @param SettingsApi   $settings_api   Settings API instance.
	 * @param UpdateManager $update_manager Update manager instance.
	 * @since 1.7.0
	 */
	public function __construct( SettingsApi $settings_api, UpdateManager $update_manager ) {
		$this->settings_api   = $settings_api;
		$this->update_manager = $update_manager;
	}

	/**
	 * {@inheritDoc}
	 */
	public function execute( ExecutionContext $context ): ExecutionResult {
		$now = Date::now();

		try {
			$manifest = $this->update_manager->fetch_manifest();
			$version  = (string) ( $manifest['version'] ?? 'unknown' );

			$this->settings_api->update_option(
				'update_last_result_json',
				peakurl_json_encode( $manifest ),
				$now,
				false
			);
			$this->settings_api->update_option( 'update_last_checked_at', $now, $now, false );
			$this->settings_api->delete_options( array( 'update_last_error' ) );

			if ( ! $context->is_manual() ) {
				try {
					$installed = $this->update_manager->apply_update( $manifest, true );
				} catch ( \Throwable $exception ) {
					$this->settings_api->update_option( 'update_last_error', $exception->getMessage(), Date::now(), false );
					return ExecutionResult::failure( 'Automatic update failed: ' . $exception->getMessage() );
				}
				if ( null !== $installed ) {
					return ExecutionResult::success( "Automatically updated to PeakURL {$version}.", array( 'installedVersion' => $version ) );
				}
			}

			return ExecutionResult::success(
				sprintf(
					'Version check complete: remote release %s found.',
					$version
				),
				array( 'latestVersion' => $version )
			);
		} catch ( \Throwable $exception ) {
			$error = $exception->getMessage();
			$this->settings_api->update_option( 'update_last_checked_at', $now, $now, false );
			$this->settings_api->update_option( 'update_last_error', $error, $now, false );

			return ExecutionResult::failure(
				sprintf(
					'Version check failed: %s',
					$error
				)
			);
		}
	}
}
