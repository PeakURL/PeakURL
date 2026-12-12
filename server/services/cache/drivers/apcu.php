<?php
/**
 * APCu in-memory cache driver for PeakURL.
 *
 * Provides high-speed shared memory object caching when APCu is available.
 *
 * @package PeakURL\Services\Cache\Drivers
 * @since 1.6.0
 */

declare(strict_types=1);

namespace PeakURL\Services\Cache\Drivers;

use PeakURL\Services\Cache\CacheDriver;
use PeakURL\Services\Cache\CacheKey;

// If this file is called directly, abort.
if ( ! defined( 'ABSPATH' ) ) {
	exit( 'Direct access forbidden.' );
}

/**
 * ApcuCache — APCu in-memory cache implementation.
 *
 * @since 1.6.0
 */
class ApcuCache extends CacheDriver {

	/** Physical key prefix for this installation. */
	private string $prefix;

	/** @param array<string, mixed> $config Runtime configuration. */
	public function __construct( array $config ) {
		$this->prefix = CacheKey::installation( $config ) . ':';
	}

	/**
	 * Determine if APCu is installed, enabled, and functioning.
	 *
	 * @return bool True if APCu is usable.
	 * @since 1.6.0
	 */
	public static function is_usable(): bool {
		return function_exists( 'apcu_enabled' ) && apcu_enabled();
	}

	/**
	 * {@inheritDoc}
	 */
	public function get( string $key ): mixed {
		$success = false;
		$value   = apcu_fetch( $this->prefix . $key, $success );

		if ( ! $success ) {
			++$this->stats['misses'];
			return null;
		}

		++$this->stats['hits'];
		return $value;
	}

	/**
	 * {@inheritDoc}
	 */
	public function set( string $key, mixed $value, int $ttl = 3600 ): bool {
		$result = apcu_store( $this->prefix . $key, $value, $ttl );
		if ( $result ) {
			++$this->stats['sets'];
		} else {
			++$this->stats['errors'];
		}
		return $result;
	}

	/**
	 * {@inheritDoc}
	 */
	public function delete( string $key ): bool {
		$result = apcu_delete( $this->prefix . $key );
		++$this->stats['deletes'];
		return $result || ! $this->has( $key );
	}

	/**
	 * {@inheritDoc}
	 */
	public function has( string $key ): bool {
		return apcu_exists( $this->prefix . $key );
	}

	/**
	 * {@inheritDoc}
	 */
	public function clear(): bool {
		return apcu_delete( $this->entries() );
	}

	/**
	 * {@inheritDoc}
	 */
	public function get_driver_name(): string {
		return 'apcu';
	}

	/**
	 * {@inheritDoc}
	 */
	public function get_stats(): array {
		$entries = $this->entries();
		return array_merge(
			array(
				'driver'    => 'apcu',
				'available' => self::is_usable(),
				'enabled'   => true,
				'sizeBytes' => $entries->getTotalSize(),
				'items'     => $entries->getTotalCount(),
			),
			$this->stats
		);
	}

	/** Select only keys owned by this installation. */
	private function entries(): \APCUIterator {
		return new \APCUIterator( '/^' . preg_quote( $this->prefix, '/' ) . '/', APC_ITER_KEY );
	}

	/**
	 * {@inheritDoc}
	 */
	public function is_available(): bool {
		return self::is_usable();
	}
}
