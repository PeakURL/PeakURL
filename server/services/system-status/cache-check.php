<?php
/**
 * Cache status helper for system status.
 *
 * @package PeakURL\Services\SystemStatus
 * @since 1.6.0
 */

declare(strict_types=1);

namespace PeakURL\Services\SystemStatus;

use PeakURL\Core\Config\Constants;
use PeakURL\Services\Cache\CacheManager;
use PeakURL\Services\Cache\Drivers\ApcuCache;
use PeakURL\Services\Cache\Drivers\FileCache;
use PeakURL\Services\Cache\Drivers\RedisCache;

// If this file is called directly, abort.
if ( ! defined( 'ABSPATH' ) ) {
	exit( 'Direct access forbidden.' );
}

/**
 * Cache — inspect the active and configured cache backends.
 *
 * @since 1.6.0
 */
class Cache {

	/**
	 * System-status context.
	 *
	 * @var Context
	 * @since 1.6.0
	 */
	private Context $context;

	/**
	 * Create a new cache status helper.
	 *
	 * @param Context $context System-status context.
	 * @since 1.6.0
	 */
	public function __construct( Context $context ) {
		$this->context = $context;
	}

	/**
	 * Get the complete cache status payload.
	 *
	 * @return array<string, mixed>
	 * @since 1.6.0
	 */
	public function cache_status(): array {
		$manager = CacheManager::current( $this->context->get_config(), $this->context->get_settings_api() );
		$config  = $manager->config;
		$active  = $manager->driver;

		$redis = $active instanceof RedisCache ? $active : new RedisCache( $config );
		$file  = $active instanceof FileCache ? $active : new FileCache( $config, $config[ Constants::CONTENT_DIR ] );

		$configured_driver = $config[ Constants::CACHE_DRIVER ];
		$active_driver     = $active->get_driver_name();
		$enabled           = ! empty( $config[ Constants::CACHE_ENABLED ] ) && 'none' !== $configured_driver;
		$status            = match ( true ) {
			! $enabled => 'disabled',
			'none' === $active_driver => 'error',
			'auto' !== $configured_driver && $active_driver !== $configured_driver => 'fallback',
			default => 'active',
		};

		$file_metrics = $file->get_metrics();
		$stats        = $active->get_stats();
		$cache_dir    = $file->get_cache_dir();
		$file_exists  = is_dir( $cache_dir );

		return array(
			'enabled'          => $enabled,
			'status'           => $status,
			'activeDriver'     => $active_driver,
			'configuredDriver' => $configured_driver,
			'path'             => $cache_dir,
			'writable'         => $file->is_available(),
			'directoryExists'  => $file_exists,
			'defaultTtl'       => (int) ( $config[ Constants::SETTING_CACHE_DEFAULT_TTL ] ?? Constants::CACHE_LINK_TTL ),
			'negativeTtl'      => (int) ( $config[ Constants::SETTING_CACHE_NEGATIVE_TTL ] ?? Constants::CACHE_NEGATIVE_TTL ),
			'sizeBytes'        => $active instanceof FileCache ? $file_metrics['sizeBytes'] : ( $stats['sizeBytes'] ?? null ),
			'fileCount'        => $active instanceof FileCache ? $file_metrics['fileCount'] : ( $stats['items'] ?? null ),
			'redis'            => array(
				'configured'    => ! empty( $config[ Constants::REDIS_HOST ] ) || $redis->is_available(),
				'host'          => ! empty( $config[ Constants::REDIS_HOST ] ) ? $config[ Constants::REDIS_HOST ] : '127.0.0.1',
				'port'          => $config[ Constants::REDIS_PORT ] ?? Constants::DEFAULT_REDIS_PORT,
				'available'     => $redis->is_available(),
				'serverVersion' => $stats['redis_info']['redis_version'] ?? null,
			),
			'apcu'             => array(
				'extensionLoaded' => extension_loaded( 'apcu' ),
				'enabled'         => (bool) filter_var( ini_get( 'apc.enabled' ), FILTER_VALIDATE_BOOLEAN ),
				'available'       => ApcuCache::is_usable(),
			),
			'file'             => array(
				'path'      => $cache_dir,
				'exists'    => $file_exists,
				'writable'  => $file->is_available(),
				'available' => $file->is_available(),
				'sizeBytes' => $file_metrics['sizeBytes'],
				'fileCount' => $file_metrics['fileCount'],
			),
		);
	}
}
