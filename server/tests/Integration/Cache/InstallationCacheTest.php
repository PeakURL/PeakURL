<?php
/**
 * Cache isolation and redirect consistency across drivers.
 *
 * @package PeakURL\Tests
 */

declare(strict_types=1);

namespace PeakURL\Tests\Integration\Cache;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use PeakURL\Core\Config\Constants;
use PeakURL\Services\Cache\CacheKey;
use PeakURL\Services\Cache\CacheManager;
use PeakURL\Services\Cache\Drivers\ApcuCache;
use PeakURL\Services\Cache\Drivers\FileCache;
use PeakURL\Services\Cache\LinkCache;
use PeakURL\Tests\Support\FilesystemHelper;
use PeakURL\Tests\Support\InMemorySettingsApi;

class InstallationCacheTest extends TestCase {

	private string $root;
	private array $config;

	protected function setUp(): void {
		$this->root   = sys_get_temp_dir() . '/peakurl-cache-' . bin2hex( random_bytes( 8 ) );
		$this->config = array(
			Constants::AUTH_KEY       => bin2hex( random_bytes( 16 ) ),
			Constants::CACHE_ENABLED  => true,
			Constants::CACHE_DRIVER   => 'file',
			Constants::CONTENT_DIR    => $this->root,
			Constants::CACHE_PATH     => $this->root,
			Constants::SITE_URL       => 'https://first.example',
			Constants::REDIS_HOST     => getenv( 'PEAKURL_TEST_REDIS_HOST' ) ?: '127.0.0.1',
			Constants::REDIS_DATABASE => 2,
		);
	}

	protected function tearDown(): void {
		FilesystemHelper::recursive_delete( $this->root );
	}

	public static function shared_drivers(): array {
		return array( array( 'file' ), array( 'apcu' ), array( 'redis' ) );
	}

	#[DataProvider( 'shared_drivers' )]
	public function test_same_code_and_plugin_keys_are_private_to_each_installation( string $driver ): void {
		if ( 'apcu' === $driver && ! ApcuCache::is_usable() ) {
			self::markTestSkipped( 'APCu is unavailable in this PHP runtime.' );
		}
		if ( 'redis' === $driver && ! getenv( 'PEAKURL_TEST_REDIS_HOST' ) ) {
			self::markTestSkipped( 'Set PEAKURL_TEST_REDIS_HOST to run against a test Redis server.' );
		}
		$this->config[ Constants::CACHE_DRIVER ] = $driver;
		$peer_config                             = array_replace( $this->config, array( Constants::SITE_URL => 'https://second.example' ) );
		$first                                   = CacheManager::resolve( $this->config, $this->root );
		$second                                  = CacheManager::resolve( $peer_config, $this->root );
		self::assertSame( $driver, $first->get_driver_name() );
		self::assertSame( $driver, $second->get_driver_name() );
		try {
			$first_links       = new LinkCache( $first, null );
			$second_links      = new LinkCache( $second, null );
			$one               = array( 'destination_url' => 'https://one.example' );
			$two               = array( 'destination_url' => 'https://two.example' );
			$unexpected_lookup = static function () {
				self::fail( 'Expected a warm cache hit.' );
			};
			self::assertSame( $one, $first_links->lookup( 'Sale', fn() => $one ) );
			self::assertNull( $first_links->lookup( 'sale', fn() => null ) );
			self::assertSame( $two, $second_links->lookup( 'Sale', fn() => $two ) );
			self::assertSame( $two, $second_links->lookup( 'sale', fn() => $two ) );
			self::assertSame( $one, $first_links->lookup( 'Sale', $unexpected_lookup ) );
			self::assertNull( $first_links->lookup( 'sale', $unexpected_lookup ) );

			foreach ( array( 'plugin-key', CacheKey::transient( 'sync' ) ) as $key ) {
				self::assertTrue( $first->set( $key, 'first' ) );
				self::assertFalse( $second->has( $key ) );
				self::assertTrue( $second->set( $key, 'second' ) );
			}
			self::assertTrue( $first->delete( 'plugin-key' ) );
			self::assertSame( 'second', $second->get( 'plugin-key' ) );
			self::assertTrue( $first->clear() );
			self::assertFalse( $first->has( CacheKey::transient( 'sync' ) ) );
			self::assertSame( 'second', $second->get( CacheKey::transient( 'sync' ) ) );
			self::assertSame( $two, $second_links->lookup( 'Sale', $unexpected_lookup ) );
			self::assertSame( $two, $second_links->lookup( 'sale', $unexpected_lookup ) );
			if ( $second instanceof FileCache ) {
				self::assertSame( 4, $second->get_metrics()['fileCount'] );
			} else {
				self::assertSame( 4, $second->get_stats()['items'] );
			}
		} finally {
			$first->clear();
			$second->clear();
		}
	}

	public function test_edits_invalidate_inactive_drivers_and_late_fills(): void {
		$options  = array();
		$settings = new InMemorySettingsApi( $options );
		$primary  = new FileCache( $this->config, $this->root );
		$fallback = new FileCache( array_replace( $this->config, array( Constants::CACHE_PATH => $this->root . '/fallback' ) ), $this->root );

		$old_request = new LinkCache( $primary, $settings );
		$old_request->lookup( 'alias', fn() => array( 'destination_url' => 'old' ) );
		$old_request->lookup( 'New', fn() => null );

		$mutation = new LinkCache( $fallback, $settings );
		$mutation->invalidate(
			array(
				'short_code' => '0',
				'alias'      => 'alias',
			),
			'New'
		);

		// An earlier request finishes filling the primary after the edit.
		$old_request->lookup( '0', fn() => array( 'destination_url' => 'old' ) );
		$fresh = new LinkCache( $primary, $settings );
		self::assertNull( $fresh->lookup( 'alias', fn() => null ) );
		$current = array(
			'destination_url' => 'current',
			'status'          => 'active',
		);
		self::assertSame( $current, $fresh->lookup( 'New', fn() => $current ) );
		self::assertSame( $current, $fresh->lookup( '0', fn() => $current ) );
	}

	public function test_zero_ttls_and_expired_rows_are_not_persisted(): void {
		$file    = new FileCache( $this->config, $this->root );
		$options = array(
			Constants::SETTING_CACHE_DEFAULT_TTL  => '0',
			Constants::SETTING_CACHE_NEGATIVE_TTL => '0',
		);
		$lookup  = new LinkCache( $file, null, $options );
		$lookup->lookup( 'found', fn() => array( 'id' => '1' ) );
		$lookup->lookup( 'absent', fn() => null );
		$lookup = new LinkCache( $file, null );
		$lookup->lookup( 'expired', fn() => array( 'expires_at' => gmdate( 'Y-m-d H:i:s', time() - 1 ) ) );
		self::assertSame( 0, $file->get_stats()['sets'] );
	}

	#[RunInSeparateProcess]
	public function test_saved_settings_and_global_helpers_use_the_same_installation(): void {
		$options  = array(
			Constants::SETTING_CACHE_DRIVER => 'file',
			'site_url'                      => 'https://installed.example',
		);
		$settings = new InMemorySettingsApi( $options );
		putenv( Constants::CACHE_PATH . '=' . $this->root );
		putenv( Constants::CACHE_DRIVER . '=none' );
		$config  = get_peakurl_config();
		$manager = CacheManager::current( $config, $settings, true );
		self::assertSame( 'file', $manager->driver->get_driver_name() );
		self::assertSame( $manager->driver, peakurl_cache() );
		self::assertTrue( set_transient( 'option', 'value' ) );
		self::assertSame( 'value', $manager->driver->get( CacheKey::transient( 'option' ) ) );
		$options[ Constants::SETTING_CACHE_ENABLED ] = '0';
		$manager                                     = CacheManager::current( $config, $settings, true );
		self::assertSame( 'none', $manager->driver->get_driver_name() );
		self::assertFalse( get_transient( 'option' ) );
	}

	public function test_invalid_redis_database_falls_back(): void {
		if ( ! getenv( 'PEAKURL_TEST_REDIS_HOST' ) ) {
			self::markTestSkipped( 'Set PEAKURL_TEST_REDIS_HOST to run against a test Redis server.' );
		}
		$config = array_replace(
			$this->config,
			array(
				Constants::CACHE_DRIVER   => 'redis',
				Constants::REDIS_DATABASE => -1,
			)
		);
		self::assertSame( ApcuCache::is_usable() ? 'apcu' : 'file', CacheManager::resolve( $config, $this->root )->get_driver_name() );
	}

	public function test_redis_purge_spans_cursor_batches_and_preserves_other_applications(): void {
		if ( ! getenv( 'PEAKURL_TEST_REDIS_HOST' ) ) {
			self::markTestSkipped( 'Set PEAKURL_TEST_REDIS_HOST to run against a test Redis server.' );
		}
		$this->config[ Constants::CACHE_DRIVER ] = 'redis';
		$cache                                   = CacheManager::resolve( $this->config, $this->root );
		self::assertSame( 'redis', $cache->get_driver_name() );

		$external = new \Redis();
		$external->connect( $this->config[ Constants::REDIS_HOST ] );
		$external->select( $this->config[ Constants::REDIS_DATABASE ] );
		$marker = 'other-app:' . bin2hex( random_bytes( 16 ) );
		try {
			$external->setex( $marker, 90, 'preserve' );
			for ( $i = 0; $i < 700; ++$i ) {
				$cache->set( 'item-' . $i, $i, 90 );
			}
			self::assertSame( 700, $cache->get_stats()['items'] );
			self::assertTrue( $cache->clear() );
			self::assertSame( 0, $cache->get_stats()['items'] );
			self::assertSame( 'preserve', $external->get( $marker ) );
		} finally {
			$external->del( $marker );
			$cache->clear();
		}
	}

	public function test_file_maintenance_preserves_unrelated_files_and_symlinks(): void {
		$file = new FileCache( $this->config, $this->root );
		$file->set( 'mine', true );
		$unrelated = $this->root . '/other-app';
		mkdir( $unrelated );
		file_put_contents( $unrelated . '/keep.cache', 'test' );
		file_put_contents( $file->get_cache_dir() . '/keep.txt', 'test' );
		symlink( $unrelated, $file->get_cache_dir() . '/ff' );
		self::assertSame( 0, $file->purge_expired() );
		self::assertTrue( $file->clear() );
		self::assertFileExists( $unrelated . '/keep.cache' );
		self::assertFileExists( $file->get_cache_dir() . '/keep.txt' );
		self::assertFileExists( $file->get_cache_dir() . '/.htaccess' );
	}

	public function test_table_prefix_and_installation_key_partition_otherwise_identical_sites(): void {
		$namespace = CacheKey::installation( $this->config );
		foreach ( array(
			Constants::AUTH_KEY    => 'other',
			Constants::DB_PREFIX   => 'other_',
			Constants::DB_DATABASE => 'other',
		) as $field => $value ) {
			self::assertNotSame( $namespace, CacheKey::installation( array_replace( $this->config, array( $field => $value ) ) ) );
		}
	}
}
