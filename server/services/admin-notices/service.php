<?php
/**
 * Dashboard admin notice service.
 *
 * @package PeakURL\Services
 * @since 1.0.3
 */

declare(strict_types=1);

namespace PeakURL\Services;

use PeakURL\Services\AdminNotices\Registry;

// If this file is called directly, abort.
if ( ! defined( 'ABSPATH' ) ) {
	exit( 'Direct access forbidden.' );
}

/**
 * Build dashboard admin notices from core services and hooks.
 *
 * @since 1.0.3
 */
class AdminNotices {

	/**
	 * Return the current dashboard admin notices.
	 *
	 * Fires the WordPress-style `admin_notices` action with a mutable
	 * registry object so core and future extensions can register
	 * structured notices without rendering HTML directly.
	 *
	 * @param array<string, mixed> $context Notice context.
	 * @return array<int, array<string, mixed>>
	 * @since 1.0.3
	 */
	public function get_notices( array $context = array() ): array {
		$registry = new Registry();

		$this->register_core_notices( $registry, $context );

		\do_action( 'admin_notices', $registry, $context );

		$notices = \apply_filters(
			'admin_notice_items',
			$registry->all(),
			$context,
			$registry,
		);

		return is_array( $notices ) ? array_values( $notices ) : $registry->all();
	}

	/**
	 * Register the built-in PeakURL dashboard notices.
	 *
	 * @param Registry             $registry Notice registry.
	 * @param array<string, mixed> $context  Notice context.
	 * @return void
	 * @since 1.0.3
	 */
	private function register_core_notices(
		Registry $registry,
		array $context
	): void {
		$this->add_update_notice( $registry, $context );
		if ( false === ( $context['license']['registered'] ?? null ) ) {
			$reason  = $context['license']['reason'] ?? null;
			$message = match ( $reason ) {
				'revoked' => __( 'This license was revoked. Request a new key to register again.', 'peakurl' ),
				'deactivated' => __( 'This installation was deactivated. You can activate it again in Settings.', 'peakurl' ),
				default => __( 'Get your free license key and enjoy more of what PeakURL has to offer.', 'peakurl' ),
			};
			$registry->add(
				array(
					'id'          => $reason ? 'license_registration_' . $reason : 'license_registration',
					'dismissible' => true,
					'type'        => 'info',
					'title'       => __( 'Unlock more features for free', 'peakurl' ),
					'message'     => $message,
					'action'      => array(
						'label' => __( 'Get a free license key', 'peakurl' ),
						'url'   => '/dashboard/settings/license',
					),
				)
			);
		}
	}

	/**
	 * Register the update-available notice when appropriate.
	 *
	 * @param Registry             $registry Notice registry.
	 * @param array<string, mixed> $context  Notice context.
	 * @return void
	 * @since 1.0.3
	 */
	private function add_update_notice(
		Registry $registry,
		array $context
	): void {
		$capabilities  = is_array( $context['capabilities'] ?? null )
			? $context['capabilities']
			: array();
		$update_status = is_array( $context['updateStatus'] ?? null )
			? $context['updateStatus']
			: array();

		if ( empty( $capabilities['manageUpdates'] ) ) {
			return;
		}

		$latest_version  = trim( (string) ( $update_status['latestVersion'] ?? '' ) );
		$current_version = trim( (string) ( $update_status['currentVersion'] ?? '' ) );
		$result          = $context['automaticUpdate'] ?? array();
		$outcome         = $result['status'] ?? '';
		if ( ( $result['version'] ?? null ) === $latest_version
			&& ( ( 'success' === $outcome && $current_version === $latest_version )
				|| ( 'failed' === $outcome && ! empty( $update_status['updateAvailable'] ) ) )
		) {
			$registry->add(
				array(
					'id'          => 'automatic_update_' . $outcome . '_' . $latest_version,
					'type'        => 'success' === $outcome ? 'success' : 'warning',
					'title'       => 'success' === $outcome
						? sprintf(
							/* translators: %s: installed version. */
							__( 'PeakURL updated automatically to version %s.', 'peakurl' ),
							$current_version
						)
						: __( 'Automatic update failed. Review the update and try again manually.', 'peakurl' ),
					'dismissible' => true,
					'action'      => array(
						'label' => __( 'Open Updates', 'peakurl' ),
						'url'   => '/dashboard/settings/updates',
					),
				)
			);
			return;
		}
		if ( empty( $update_status['updateAvailable'] ) ) {
			return;
		}

		$title = '' !== $latest_version
			? sprintf(
				/* translators: %s: latest PeakURL version number. */
				__( 'PeakURL %s is available.', 'peakurl' ),
				$latest_version,
			)
			: __( 'A new PeakURL update is available.', 'peakurl' );
		$message = '' !== $latest_version && '' !== $current_version
			? sprintf(
				/* translators: 1: current version, 2: latest version. */
				__( 'You are running PeakURL %1$s. View the <button type="button" class="underline hover:opacity-100 js-update-details-trigger">release notes</button> and install %2$s from the Updates page.', 'peakurl' ),
				$current_version,
				$latest_version,
			)
			: __( 'View the <button type="button" class="underline hover:opacity-100 js-update-details-trigger">release notes</button> and install the latest release from the Updates page.', 'peakurl' );

		$registry->add(
			array(
				'id'      => 'update_available',
				'type'    => 'info',
				'title'   => $title,
				'message' => $message,
				'action'  => array(
					'label' => __( 'Open Updates', 'peakurl' ),
					'url'   => '/dashboard/settings/updates',
				),
			),
		);
	}
}
