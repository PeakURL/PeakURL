<?php
/**
 * Standardised cache key generator for PeakURL.
 *
 * Separates physical installation namespaces from logical application keys.
 *
 * @package PeakURL\Services\Cache
 * @since 1.6.0
 */

declare(strict_types=1);

namespace PeakURL\Services\Cache;

use PeakURL\Core\Config\Constants;

// If this file is called directly, abort.
if ( ! defined( 'ABSPATH' ) ) {
	exit( 'Direct access forbidden.' );
}

/**
 * CacheKey — central key factory for all cache entries.
 *
 * @since 1.6.0
 */
final class CacheKey {

	/** Prevent instantiation. */
	private function __construct() {}

	/**
	 * Identify an installation across web workers, CLI processes and cache drivers.
	 *
	 * Use installed configuration only. The installation key distinguishes sites
	 * with identical container paths and local database connection names.
	 *
	 * @param array<string, mixed> $config Runtime configuration.
	 * @return string Filesystem- and Redis-pattern-safe namespace.
	 */
	public static function installation( array $config ): string {
		$identity = array(
			rtrim( (string) ( $config[ Constants::SITE_URL ] ?? '' ), '/' ),
			(string) ( $config[ Constants::DB_HOST ] ?? '' ),
			(string) ( $config[ Constants::DB_PORT ] ?? '' ),
			(string) ( $config[ Constants::DB_DATABASE ] ?? '' ),
			(string) ( $config[ Constants::DB_PREFIX ] ?? '' ),
			(string) ( $config[ Constants::AUTH_KEY ] ?? '' ),
		);
		if ( empty( $config[ Constants::AUTH_KEY ] ) ) {
			$identity[] = $config[ Constants::CONTENT_DIR ] ?? ABSPATH;
		}
		return 'peakurl-' . hash( 'sha256', serialize( $identity ) );
	}

	/**
	 * Build a lookup key preserving the database's binary code/alias collation.
	 *
	 * @param string $identifier Public short code or alias.
	 * @return string Logical cache key.
	 */
	public static function link_lookup( string $identifier ): string {
		return 'link:lookup:' . $identifier;
	}

	/**
	 * Build cache key for WordPress-style transients.
	 *
	 * @param string $name Transient identifier.
	 * @return string Cache key.
	 * @since 1.6.0
	 */
	public static function transient( string $name ): string {
		return 'transient:' . trim( $name );
	}
}
