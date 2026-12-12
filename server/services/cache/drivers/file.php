<?php
/**
 * Filesystem cache driver for PeakURL.
 *
 * Universal zero-configuration cache driver storing atomic JSON envelopes
 * inside the protected persistent content/cache directory.
 *
 * @package PeakURL\Services\Cache\Drivers
 * @since 1.6.0
 */

declare(strict_types=1);

namespace PeakURL\Services\Cache\Drivers;

use PeakURL\Core\Config\Constants;
use PeakURL\Services\Cache\CacheDriver;
use PeakURL\Services\Cache\CacheKey;

// If this file is called directly, abort.
if ( ! defined( 'ABSPATH' ) ) {
	exit( 'Direct access forbidden.' );
}

/**
 * FileCache — filesystem-backed transient/object cache.
 *
 * @since 1.6.0
 */
class FileCache extends CacheDriver {

	/**
	 * Absolute base directory for file cache storage.
	 *
	 * @var string
	 * @since 1.6.0
	 */
	private string $cache_dir;

	/**
	 * Create a new filesystem cache instance.
	 *
	 * @param array<string, mixed> $config      Runtime configuration.
	 * @param string               $content_dir Installation content directory.
	 */
	public function __construct( array $config, string $content_dir ) {
		$this->cache_dir = self::directory( $config, $content_dir );
		$this->ensure_directory_structure();
	}

	/**
	 * Locate the install-owned directory, including when several sites share a custom root.
	 *
	 * @param array<string, mixed> $config      Runtime configuration.
	 * @param string               $content_dir Installation content directory.
	 */
	public static function directory( array $config, string $content_dir ): string {
		$config[ Constants::CONTENT_DIR ] ??= $content_dir;
		$root                               = (string) ( $config[ Constants::CACHE_PATH ] ?? '' );
		if ( '' === $root ) {
			$root = rtrim( $content_dir, '/\\' ) . '/' . Constants::CACHE_DIRECTORY;
		}
		return rtrim( $root, '/\\' ) . '/' . CacheKey::installation( $config );
	}

	/**
	 * {@inheritDoc}
	 */
	public function get( string $key ): mixed {
		$path = $this->get_cache_file_path( $key );

		if ( ! $this->is_owned_path( $path ) || ! is_file( $path ) ) {
			++$this->stats['misses'];
			return null;
		}

		$raw = @file_get_contents( $path );
		if ( false === $raw || '' === $raw ) {
			++$this->stats['misses'];
			return null;
		}

		try {
			$data = json_decode( $raw, true, 512, JSON_THROW_ON_ERROR );
		} catch ( \Throwable ) {
			++$this->stats['errors'];
			++$this->stats['misses'];
			return null;
		}

		if ( ! is_array( $data ) || ! isset( $data['expires_at'], $data['value'] ) ) {
			++$this->stats['misses'];
			return null;
		}

		$expires_at = (int) $data['expires_at'];
		if ( $expires_at > 0 && time() >= $expires_at ) {
			++$this->stats['misses'];
			return null;
		}

		++$this->stats['hits'];
		return $data['value'];
	}

	/**
	 * {@inheritDoc}
	 */
	public function set( string $key, mixed $value, int $ttl = 3600 ): bool {
		$path = $this->get_cache_file_path( $key );
		$dir  = dirname( $path );

		if ( ! $this->is_owned_path( $path ) || ( ! is_dir( $dir ) && ! @mkdir( $dir, 0755, true ) && ! is_dir( $dir ) ) ) {
			++$this->stats['errors'];
			return false;
		}

		$envelope = array(
			'expires_at' => $ttl > 0 ? time() + $ttl : 0,
			'value'      => $value,
		);

		try {
			$encoded = json_encode( $envelope, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR );
		} catch ( \Throwable ) {
			++$this->stats['errors'];
			return false;
		}

		// Write atomically using a temporary file.
		$tmp_path = $path . '.' . bin2hex( random_bytes( 6 ) ) . '.tmp';
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Probing atomic file write.
		if ( false === @file_put_contents( $tmp_path, $encoded, LOCK_EX ) ) {
			++$this->stats['errors'];
			@unlink( $tmp_path );
			return false;
		}

		if ( ! @rename( $tmp_path, $path ) ) {
			++$this->stats['errors'];
			@unlink( $tmp_path );
			return false;
		}

		++$this->stats['sets'];
		return true;
	}

	/**
	 * {@inheritDoc}
	 */
	public function delete( string $key ): bool {
		$path = $this->get_cache_file_path( $key );
		if ( ! $this->is_owned_path( $path ) || ( is_file( $path ) && ! @unlink( $path ) && file_exists( $path ) ) ) {
			++$this->stats['errors'];
			return false;
		}
		++$this->stats['deletes'];
		return true;
	}

	/**
	 * {@inheritDoc}
	 */
	public function has( string $key ): bool {
		return null !== $this->get( $key );
	}

	/**
	 * {@inheritDoc}
	 */
	public function clear(): bool {
		$success = true;
		try {
			foreach ( $this->files() as $path ) {
				if ( ! @unlink( $path ) && file_exists( $path ) ) {
					$success = false;
				}
			}
		} catch ( \UnexpectedValueException ) {
			return false;
		}
		return $success && $this->is_available();
	}

	/**
	 * {@inheritDoc}
	 */
	public function get_driver_name(): string {
		return 'file';
	}

	/**
	 * {@inheritDoc}
	 */
	public function get_stats(): array {
		return array_merge(
			array(
				'driver'    => 'file',
				'available' => $this->is_available(),
				'enabled'   => true,
				'path'      => $this->cache_dir,
				'writable'  => is_writable( $this->cache_dir ),
			),
			$this->stats
		);
	}

	/**
	 * {@inheritDoc}
	 */
	public function is_available(): bool {
		return ! is_link( $this->cache_dir ) && is_dir( $this->cache_dir ) && is_readable( $this->cache_dir ) && is_writable( $this->cache_dir ) && is_file( $this->cache_dir . '/.htaccess' ) && ! is_link( $this->cache_dir . '/.htaccess' );
	}

	/**
	 * Get the absolute cache directory path.
	 *
	 * @return string Directory path.
	 * @since 1.6.0
	 */
	public function get_cache_dir(): string {
		return $this->cache_dir;
	}

	/**
	 * Sweep and purge expired cache files while preserving root security files.
	 *
	 * @return int Number of deleted expired files.
	 * @since 1.7.0
	 */
	public function purge_expired(): int {
		$deleted = 0;
		$now     = time();
		foreach ( $this->files() as $path ) {
			$envelope = json_decode( (string) @file_get_contents( $path ), true );
			if ( isset( $envelope['expires_at'], $envelope['value'] ) &&
				( 0 === $envelope['expires_at'] || $envelope['expires_at'] > $now ) ) {
				continue;
			}
			if ( @unlink( $path ) ) {
				++$deleted;
			}
		}
		return $deleted;
	}

	/** Yield only filenames and partitions generated by this driver. */
	private function files(): \Generator {
		if ( ! $this->is_available() ) {
			return;
		}
		foreach ( new \FilesystemIterator( $this->cache_dir ) as $partition ) {
			if ( $partition->isLink() || ! $partition->isDir() || ! preg_match( '/^[0-9a-f]{2}$/D', $partition->getFilename() ) ) {
				continue;
			}
			foreach ( new \FilesystemIterator( $partition->getPathname() ) as $file ) {
				if ( ! $file->isLink() && $file->isFile() && preg_match( '/^[0-9a-f]{64}\.cache$/D', $file->getFilename() ) ) {
					yield $file->getPathname();
				}
			}
		}
	}

	/** Return this installation's filesystem footprint for dashboard diagnostics. */
	public function get_metrics(): array {
		$size  = 0;
		$count = 0;
		try {
			foreach ( $this->files() as $path ) {
				$size += (int) @filesize( $path );
				++$count;
			}
		} catch ( \UnexpectedValueException ) {
			$size  = null;
			$count = null;
		}
		return array(
			'sizeBytes' => $size,
			'fileCount' => $count,
		);
	}

	/**
	 * Reject symbolic links within the cache tree.
	 *
	 * @param string $path Generated cache path.
	 */
	private function is_owned_path( string $path ): bool {
		return ! is_link( $this->cache_dir ) && ! is_link( dirname( $path ) ) && ! is_link( $path );
	}

	/**
	 * Convert a logical cache key into a partitioned filesystem path.
	 *
	 * @param string $key Logical cache key.
	 * @return string Absolute file path.
	 * @since 1.6.0
	 */
	private function get_cache_file_path( string $key ): string {
		$hash = hash( 'sha256', $key );
		return $this->cache_dir . '/' . substr( $hash, 0, 2 ) . '/' . $hash . '.cache';
	}

	/**
	 * Ensure the cache root directory and security guards exist.
	 *
	 * @return void
	 * @since 1.6.0
	 */
	private function ensure_directory_structure(): void {
		if ( is_link( $this->cache_dir ) ) {
			return;
		}
		if ( ! is_dir( $this->cache_dir ) ) {
			@mkdir( $this->cache_dir, 0755, true );
		}

		if ( is_dir( $this->cache_dir ) ) {
			// Web server access deny policy.
			$htaccess = $this->cache_dir . '/.htaccess';
			if ( ! file_exists( $htaccess ) && ! is_link( $htaccess ) ) {
				// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Writing htaccess guard.
				@file_put_contents(
					$htaccess,
					"# Protect PeakURL cache directory\n<IfModule authz_core_module>\n    Require all denied\n</IfModule>\n<IfModule !authz_core_module>\n    Deny from all\n</IfModule>\n"
				);
			}

			// Empty index.html for servers ignoring .htaccess.
			$index = $this->cache_dir . '/index.html';
			if ( ! file_exists( $index ) && ! is_link( $index ) ) {
				// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Writing index guard.
				@file_put_contents( $index, "<!DOCTYPE html><html><head><title>403 Forbidden</title></head><body><p>Directory access is forbidden.</p></body></html>\n" );
			}
		}
	}
}
