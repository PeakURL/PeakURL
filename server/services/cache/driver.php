<?php
/**
 * Shared behavior for persistent object cache drivers.
 *
 * @package PeakURL\Services\Cache
 */

declare(strict_types=1);

namespace PeakURL\Services\Cache;

if ( ! defined( 'ABSPATH' ) ) {
	exit( 'Direct access forbidden.' );
}

abstract class CacheDriver implements CacheInterface {

	/** @var array<string, int> Operations observed by this driver in the current request. */
	protected array $stats = array(
		'hits'    => 0,
		'misses'  => 0,
		'sets'    => 0,
		'deletes' => 0,
		'errors'  => 0,
	);

	/**
	 * {@inheritDoc}
	 */
	public function remember( string $key, int $ttl, callable $callback ): mixed {
		$cached = $this->get( $key );
		if ( null !== $cached ) {
			return $cached;
		}

		$value = $callback();
		$this->set( $key, $value, $ttl );
		return $value;
	}
}
