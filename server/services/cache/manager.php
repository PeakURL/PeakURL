<?php
/**
 * Central cache resolution manager for PeakURL.
 *
 * Resolves the appropriate cache driver based on configuration and server
 * runtime capabilities, following the contract:
 * Redis (healthy) -> APCu (healthy) -> Filesystem (writable) -> NullCache.
 *
 * @package PeakURL\Services\Cache
 * @since 1.6.0
 */

declare(strict_types=1);

namespace PeakURL\Services\Cache;

use PeakURL\Api\SettingsApi;
use PeakURL\Core\Config\Constants;
use PeakURL\Core\Config\Environment;
use PeakURL\Services\Cache\Drivers\ApcuCache;
use PeakURL\Services\Cache\Drivers\FileCache;
use PeakURL\Services\Cache\Drivers\NullCache;
use PeakURL\Services\Cache\Drivers\RedisCache;

// If this file is called directly, abort.
if ( ! defined( 'ABSPATH' ) ) {
	exit( 'Direct access forbidden.' );
}

/**
 * CacheManager — factory for resolving the active cache driver.
 *
 * @since 1.6.0
 */
final class CacheManager {

	/** @var array<string, mixed> Effective runtime and dashboard options. */
	public readonly array $config;

	/** Cache shared by core services and plugin helpers in this request. */
	public readonly CacheInterface $driver;

	/** Public redirect lookup policy for the active driver. */
	public readonly LinkCache $links;

	/**
	 * @param array<string, mixed> $config       Raw runtime configuration.
	 * @param SettingsApi|null     $settings_api Installation settings when available.
	 */
	private function __construct( array $config, ?SettingsApi $settings_api ) {
		$keys    = array(
			'site_url',
			Constants::SETTING_CACHE_ENABLED,
			Constants::SETTING_CACHE_DRIVER,
			Constants::SETTING_CACHE_DEFAULT_TTL,
			Constants::SETTING_CACHE_NEGATIVE_TTL,
			...LinkCache::revision_keys(),
		);
		$options = $settings_api?->get_options( $keys ) ?? array();

		if ( ! empty( $options['site_url'] ) ) {
			$config[ Constants::SITE_URL ] = $options['site_url'];
		}
		if ( isset( $options[ Constants::SETTING_CACHE_ENABLED ] ) && '' !== $options[ Constants::SETTING_CACHE_ENABLED ] ) {
			$config[ Constants::CACHE_ENABLED ] = filter_var( $options[ Constants::SETTING_CACHE_ENABLED ], FILTER_VALIDATE_BOOLEAN );
		}
		$driver = strtolower( trim( $options[ Constants::SETTING_CACHE_DRIVER ] ?? '' ) );
		if ( '' === $driver ) {
			$driver = (string) ( $config[ Constants::CACHE_DRIVER ] ?? Constants::CACHE_DEFAULT_DRIVER );
		}
		$config[ Constants::CACHE_DRIVER ] = match ( $driver ) {
			'filesystem' => 'file',
			'null' => 'none',
			default => $driver,
		};
		$config[ Constants::CONTENT_DIR ] ??= Environment::get_instance()->get_content_path();
		$this->config                       = $config + $options;
		$this->driver                       = self::resolve( $this->config, $config[ Constants::CONTENT_DIR ] );
		$this->links                        = new LinkCache( $this->driver, $settings_api, $this->config );
	}

	/**
	 * Get the shared request cache, rebuilding after a dashboard settings change.
	 *
	 * @param array<string, mixed>|null $config       Raw installation configuration.
	 * @param SettingsApi|null          $settings_api Optional settings dependency.
	 * @param bool                      $refresh      Reload persisted options.
	 */
	public static function current( ?array $config = null, ?SettingsApi $settings_api = null, bool $refresh = false ): self {
		static $manager       = null;
		static $last_config   = null;
		static $last_settings = null;

		$config ??= get_peakurl_config();
		if ( $refresh || $config !== $last_config || ( null !== $settings_api && $settings_api !== $last_settings ) ) {
			if ( null === $settings_api && ! empty( $config[ Constants::DB_DATABASE ] ) ) {
				try {
					$settings_api = get_settings_api( $config );
				} catch ( \PDOException ) {
					// Standalone helpers can use runtime defaults before the database is online.
				}
			}
			$manager       = new self( $config, $settings_api );
			$last_settings = $settings_api;
			$last_config   = $config;
		}
		return $manager;
	}

	/**
	 * Resolve a usable driver for effective installation settings.
	 *
	 * @param array<string, mixed> $config      Effective configuration.
	 * @param string               $content_dir Installation content directory.
	 */
	public static function resolve( array $config, string $content_dir ): CacheInterface {
		$config[ Constants::CONTENT_DIR ] ??= $content_dir;
		$driver                             = $config[ Constants::CACHE_DRIVER ] ?? Constants::CACHE_DEFAULT_DRIVER;
		if ( empty( $config[ Constants::CACHE_ENABLED ] ) || in_array( $driver, array( 'none', 'null' ), true ) ) {
			return new NullCache();
		}
		if ( 'apcu' === $driver && ApcuCache::is_usable() ) {
			return new ApcuCache( $config );
		}
		if ( ! in_array( $driver, array( 'file', 'filesystem' ), true ) ) {
			$redis = new RedisCache( $config );
			if ( $redis->is_available() ) {
				return $redis;
			}
			if ( ApcuCache::is_usable() ) {
				return new ApcuCache( $config );
			}
		}
		$file = new FileCache( $config, $content_dir );
		return $file->is_available() ? $file : new NullCache();
	}
}
