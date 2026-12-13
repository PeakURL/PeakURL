<?php
/**
 * Dashboard update installer helpers.
 *
 * @package PeakURL\Services\Update
 * @since 1.0.14
 */

declare(strict_types=1);

namespace PeakURL\Services\Update;

use PeakURL\Core\Config\Constants;
use PeakURL\Core\Config\Environment;
use PeakURL\Utils\File;

// If this file is called directly, abort.
if ( ! defined( 'ABSPATH' ) ) {
	exit( 'Direct access forbidden.' );
}

/**
 * Installer — release package download, extraction, and apply flow.
 *
 * Coordinates the full update operation while delegating path, workspace,
 * transport, and file-sync concerns to narrower helpers.
 *
 * @since 1.0.14
 */
class Installer {

	/**
	 * Shared updater context helper.
	 *
	 * @var Context
	 * @since 1.0.14
	 */
	private readonly Context $context;

	/**
	 * Shared updater filesystem helper.
	 *
	 * @var Filesystem
	 * @since 1.0.14
	 */
	private readonly Filesystem $filesystem;

	/**
	 * Shared updater HTTP client.
	 *
	 * @var Client
	 * @since 1.0.14
	 */
	private readonly Client $client;

	/**
	 * Shared updater workspace helper.
	 *
	 * @var Workspace
	 * @since 1.0.14
	 */
	private readonly Workspace $workspace;

	/**
	 * Shared updater release-file helper.
	 *
	 * @var ReleaseFiles
	 * @since 1.0.14
	 */
	private readonly ReleaseFiles $files;

	/**
	 * Create a new update package helper.
	 *
	 * @param Context     $context     Shared updater context helper.
	 * @param Filesystem  $filesystem  Shared updater filesystem helper.
	 * @param Client      $client      Shared updater HTTP client.
	 * @param Workspace   $workspace   Shared updater workspace helper.
	 * @param ReleaseFiles $files      Shared updater release-file helper.
	 * @since 1.0.14
	 */
	public function __construct(
		Context $context,
		Filesystem $filesystem,
		Client $client,
		Workspace $workspace,
		ReleaseFiles $files
	) {
		$this->context    = $context;
		$this->filesystem = $filesystem;
		$this->client     = $client;
		$this->workspace  = $workspace;
		$this->files      = $files;
	}

	/**
	 * Apply an update from a normalized manifest payload.
	 *
	 * @param array<string, string> $manifest Normalized update manifest.
	 * @param callable|null         $verifier Optional verification callback invoked after release files
	 *                                        are staged but before committing (deleting backup).
	 * @param bool $automatic Whether the scheduled version check requested installation.
	 * @return array<string, string>|null Null when a scheduled update is no longer eligible.
	 *
	 * @throws \RuntimeException On any apply failure.
	 * @since 1.0.14
	 * @since 1.7.1 Added $verifier parameter for pre-commit verification before backup cleanup.
	 */
	public function apply( array $manifest, ?callable $verifier = null, bool $automatic = false ): ?array {
		$availability = $this->context->get_availability();

		if ( ! $availability['allowed'] ) {
			throw new \RuntimeException( (string) $availability['reason'] );
		}

		$package_url = trim(
			(string) ( $manifest['packageUrl'] ?? $manifest['downloadUrl'] ?? '' ),
		);
		$version     = trim( (string) ( $manifest['version'] ?? '' ) );

		if ( '' === $package_url || '' === $version ) {
			throw new \RuntimeException(
				__( 'The update manifest is missing a package URL or version.', 'peakurl' ),
			);
		}

		if ( PHP_VERSION_ID < 80300 ) {
			throw new \RuntimeException(
				__( 'PeakURL requires PHP 8.3.0 or higher. Please upgrade your PHP runtime before applying updates.', 'peakurl' ),
			);
		}

		$minimum_php = trim( (string) ( $manifest['minimumPhp'] ?? '' ) );
		if ( '' !== $minimum_php && ! version_compare( PHP_VERSION, $minimum_php, '>=' ) ) {
			throw new \RuntimeException(
				sprintf(
					/* translators: 1: target release version, 2: required PHP version, 3: current PHP version */
					__( 'PeakURL %1$s requires PHP %2$s or higher. Your server is currently running PHP %3$s.', 'peakurl' ),
					$version,
					$minimum_php,
					PHP_VERSION,
				),
			);
		}

		$package_url = $this->client->get_https_url(
			$package_url,
			__( 'release package URL', 'peakurl' ),
		);

		$lock           = $this->workspace->acquire_lock();
		$working_dir    = $this->filesystem->join_path(
			$this->context->get_storage_dir(),
			'tmp',
			gmdate( 'Ymd-His' ) . '-' . bin2hex( random_bytes( 4 ) ),
		);
		$extract_dir    = $this->filesystem->join_path( $working_dir, 'package' );
		$zip_path       = $this->filesystem->join_path( $working_dir, 'package.zip' );
		$backup_dir     = $this->filesystem->join_path(
			$this->context->get_storage_dir(),
			'backups',
			gmdate( 'Ymd-His' ) . '-' . preg_replace( '/[^0-9A-Za-z.\-_]/', '-', $version ),
		);
		$backed_up      = false;
		$rollback_paths = array();
		$content_paths  = array();

		try {
			$root = Environment::get_instance()->get_source_root();
			if ( $automatic && trim( (string) file_get_contents( $root . '/.version' ) ) !== $this->context->get_current_version() ) {
				return null;
			}
			$this->filesystem->mkdir_p( $working_dir );
			$this->filesystem->mkdir_p( $extract_dir );
			$this->workspace->enable_maintenance_mode( $version );
			$this->download( $package_url, $zip_path );
			$this->verify_checksum(
				$zip_path,
				(string) ( $manifest['checksumSha256'] ?? '' ),
			);
			$this->extract( $zip_path, $extract_dir );

			$source_root = $this->get_package_root( $extract_dir );
			if ( $automatic ) {
				// Leave schema upgrades to the manual updater.
				$constants = $source_root . '/core/config/constants.php';
				if ( ! is_readable( $constants ) || ! preg_match( '/public const int DB_SCHEMA_VERSION = (\d+);/', (string) file_get_contents( $constants ), $matches )
					|| Constants::DB_SCHEMA_VERSION !== (int) $matches[1] ) {
					return null;
				}
			}
			$installed_paths = $this->files->get_release_paths( $root );
			$package_paths   = $this->files->get_release_paths( $source_root );
			$rollback_paths  = $this->files->merge_release_paths(
				$installed_paths,
				$package_paths,
			);
			$content_paths   = $this->files->get_content_paths( $source_root );
			$this->files->backup_release_paths(
				$installed_paths,
				$backup_dir,
			);
			$this->files->backup_content_paths(
				$content_paths,
				$backup_dir,
			);
			$backed_up = true;

			$this->files->replace_release_paths(
				$installed_paths,
				$package_paths,
				$source_root,
			);
			$this->files->copy_content_paths(
				$content_paths,
				$source_root,
			);

			if ( null !== $verifier ) {
				$verifier( $version, $manifest );
			}

			$this->filesystem->delete( $backup_dir );

			return array(
				'version'    => $version,
				'packageUrl' => $package_url,
				'backupPath' => $backup_dir,
				'appliedAt'  => gmdate( DATE_ATOM ),
			);
		} catch ( \Throwable $exception ) {
			if ( $backed_up ) {
				try {
					$this->files->restore_release_paths(
						$rollback_paths,
						$backup_dir,
					);
					$this->files->restore_content_paths(
						$content_paths,
						$backup_dir,
					);
					$this->filesystem->delete( $backup_dir );
				} catch ( \Throwable $rollback_exception ) {
					throw new \RuntimeException(
						__( 'PeakURL could not apply the update and the rollback failed. ', 'peakurl' ) .
						$rollback_exception->getMessage(),
						0,
						$rollback_exception,
					);
				}
			}

			throw new \RuntimeException(
				__( 'PeakURL could not apply the update. ', 'peakurl' ) . $exception->getMessage(),
				0,
				$exception,
			);
		} finally {
			$this->workspace->disable_maintenance_mode();
			$this->filesystem->delete( $working_dir );
			$this->workspace->release_lock( $lock );
			$this->workspace->cleanup_storage();
		}
	}

	/**
	 * Download a release package from a URL.
	 *
	 * @param string $url         Remote package URL.
	 * @param string $target_path Local file path to write the download.
	 * @return void
	 *
	 * @throws \RuntimeException On download or write failure.
	 * @since 1.0.14
	 */
	private function download( string $url, string $target_path ): void {
		$body = $this->client->get( $url, 'application/zip' );

		if ( false === file_put_contents( $target_path, $body, LOCK_EX ) ) {
			throw new \RuntimeException(
				__( 'PeakURL could not store the downloaded release package.', 'peakurl' ),
			);
		}
	}

	/**
	 * Verify a downloaded file against an expected SHA-256 checksum.
	 *
	 * @param string $file_path         Local file path.
	 * @param string $expected_checksum Expected hex-encoded SHA-256 hash.
	 * @return void
	 *
	 * @throws \RuntimeException On checksum mismatch.
	 * @since 1.0.14
	 */
	private function verify_checksum(
		string $file_path,
		string $expected_checksum
	): void {
		$expected_checksum = strtolower( trim( $expected_checksum ) );

		if ( '' === $expected_checksum ) {
			throw new \RuntimeException(
				__( 'The update manifest did not include a SHA-256 checksum.', 'peakurl' ),
			);
		}

		$actual_checksum = hash_file( 'sha256', $file_path );

		if ( false === $actual_checksum ) {
			throw new \RuntimeException(
				__( 'PeakURL could not verify the downloaded release checksum.', 'peakurl' ),
			);
		}

		if ( ! hash_equals( $expected_checksum, strtolower( $actual_checksum ) ) ) {
			throw new \RuntimeException(
				__( 'The downloaded release checksum did not match the manifest.', 'peakurl' ),
			);
		}
	}

	/**
	 * Extract a zip archive to a directory.
	 *
	 * @param string $zip_path     Path to the zip file.
	 * @param string $extract_path Target extraction directory.
	 * @return void
	 *
	 * @throws \RuntimeException On open or extraction failure.
	 * @since 1.0.14
	 */
	private function extract( string $zip_path, string $extract_path ): void {
		$zip = new \ZipArchive();

		if ( true !== $zip->open( $zip_path ) ) {
			throw new \RuntimeException(
				__( 'PeakURL could not open the downloaded release archive.', 'peakurl' ),
			);
		}

		try {
			$this->validate_archive( $zip );

			if ( ! $zip->extractTo( $extract_path ) ) {
				throw new \RuntimeException(
					__( 'PeakURL could not extract the downloaded release archive.', 'peakurl' ),
				);
			}
		} finally {
			$zip->close();
		}
	}

	/**
	 * Validate release archive entries before extraction.
	 *
	 * @param \ZipArchive $zip Open release archive.
	 * @return void
	 *
	 * @throws \RuntimeException When the archive contains an unsafe path.
	 * @since 1.1.1
	 */
	private function validate_archive( \ZipArchive $zip ): void {
		for ( $index = 0, $file_count = count( $zip ); $index < $file_count; $index++ ) {
			$name = $zip->getNameIndex( $index );

			if ( ! is_string( $name ) || ! File::is_valid_archive_path( $name ) ) {
				throw new \RuntimeException(
					__( 'The downloaded release archive contains an unsafe file path.', 'peakurl' ),
				);
			}

			$attributes = 0;

			if (
				$zip->getExternalAttributesIndex(
					$index,
					$operating_system,
					$attributes,
				) &&
				0120000 === ( ( $attributes >> 16 ) & 0170000 )
			) {
				throw new \RuntimeException(
					__( 'The downloaded release archive contains an unsupported symbolic link.', 'peakurl' ),
				);
			}
		}
	}

	/**
	 * Resolve the actual root directory inside an extracted archive.
	 *
	 * @param string $extract_path Extraction directory.
	 * @return string
	 *
	 * @throws \RuntimeException When the package structure is unrecognized.
	 * @since 1.0.14
	 */
	private function get_package_root( string $extract_path ): string {
		if ( $this->is_release_root( $extract_path ) ) {
			return $extract_path;
		}

		$scan_results = scandir( $extract_path );

		if ( false === $scan_results ) {
			$scan_results = array();
		}

		$entries = array_values(
			array_filter(
				$scan_results,
				static function ( string $entry ): bool {
					return '.' !== $entry && '..' !== $entry;
				},
			),
		);

		if ( 1 !== count( $entries ) ) {
			throw new \RuntimeException(
				__( 'PeakURL could not determine the extracted package root.', 'peakurl' ),
			);
		}

		$nested_root = $this->filesystem->join_path( $extract_path, $entries[0] );

		if ( is_dir( $nested_root ) && $this->is_release_root( $nested_root ) ) {
			return $nested_root;
		}

		throw new \RuntimeException(
			__( 'PeakURL could not validate the extracted package structure.', 'peakurl' ),
		);
	}

	/**
	 * Check whether an extracted package root contains a valid release layout.
	 *
	 * @param string $root_path Candidate package root.
	 * @return bool
	 * @since 1.0.14
	 */
	private function is_release_root( string $root_path ): bool {
		if ( ! file_exists( $this->filesystem->join_path( $root_path, 'index.php' ) ) ) {
			return false;
		}

		return is_dir( $this->filesystem->join_path( $root_path, 'core' ) ) ||
			is_dir( $this->filesystem->join_path( $root_path, 'server' ) );
	}
}
