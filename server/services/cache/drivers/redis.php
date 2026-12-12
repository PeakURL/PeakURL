<?php
/**
 * Redis cache driver for PeakURL.
 *
 * Provides high-performance in-memory object caching for multi-worker and
 * multi-server environments when Redis is configured and available.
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
 * RedisCache — Redis-backed object and transient cache.
 *
 * @since 1.6.0
 */
class RedisCache extends CacheDriver {

	/** Bound the delay a stalled cache can add to a request. */
	private const float TIMEOUT_SECONDS = 1.0;

	/**
	 * Connected Redis instance.
	 *
	 * @var \Redis|null
	 * @since 1.6.0
	 */
	private ?\Redis $client = null;

	/**
	 * Redis connection configuration.
	 *
	 * @var array<string, mixed>
	 * @since 1.6.0
	 */
	private array $config;

	/** Physical key prefix for this installation. */
	private string $prefix;

	/**
	 * Create a new Redis cache instance.
	 *
	 * @param array<string, mixed> $config Application configuration map.
	 * @since 1.6.0
	 */
	public function __construct( array $config ) {
		$this->config = $config;
		$this->prefix = CacheKey::installation( $config ) . ':';
		$this->connect();
	}

	/**
	 * Connect to the selected database and verify this connection can serve cache traffic.
	 */
	private function connect(): void {
		if ( ! class_exists( \Redis::class ) ) {
			return;
		}

		$host     = (string) ( $this->config[ Constants::REDIS_HOST ] ?? '' );
		$port     = (int) ( $this->config[ Constants::REDIS_PORT ] ?? Constants::DEFAULT_REDIS_PORT );
		$database = (int) ( $this->config[ Constants::REDIS_DATABASE ] ?? Constants::DEFAULT_REDIS_DATABASE );
		$password = (string) ( $this->config[ Constants::REDIS_PASSWORD ] ?? '' );

		try {
			$redis = new \Redis();
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Connection failures trigger driver fallback.
			if ( ! @$redis->connect( '' === $host ? '127.0.0.1' : $host, $port, self::TIMEOUT_SECONDS ) ) {
				return;
			}
			$redis->setOption( \Redis::OPT_READ_TIMEOUT, self::TIMEOUT_SECONDS );
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Authentication failures trigger driver fallback.
			if ( '' !== $password && ! @$redis->auth( $password ) ) {
				return;
			}
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Reject an unavailable database without using database zero.
			if ( 0 !== $database && ! @$redis->select( $database ) ) {
				return;
			}

			$test_key = $this->prefix . 'probe:' . bin2hex( random_bytes( 12 ) );
			if ( $redis->setex( $test_key, 5, 'ok' ) && 'ok' === $redis->get( $test_key ) && 1 === $redis->del( $test_key ) ) {
				$this->client = $redis;
			}
		} catch ( \RedisException | \ValueError ) {
			// The resolver will try the next driver.
		}
	}

	/**
	 * {@inheritDoc}
	 */
	public function get( string $key ): mixed {
		if ( null === $this->client ) {
			++$this->stats['misses'];
			return null;
		}

		try {
			$raw = $this->client->get( $this->prefix . $key );
			if ( false === $raw || null === $raw ) {
				++$this->stats['misses'];
				return null;
			}

			$value = json_decode( (string) $raw, true, 512, JSON_THROW_ON_ERROR );
			++$this->stats['hits'];
			return $value;
		} catch ( \Throwable ) {
			++$this->stats['errors'];
			++$this->stats['misses'];
			return null;
		}
	}

	/**
	 * {@inheritDoc}
	 */
	public function set( string $key, mixed $value, int $ttl = 3600 ): bool {
		if ( null === $this->client ) {
			++$this->stats['errors'];
			return false;
		}

		try {
			$encoded = json_encode( $value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR );
			$res     = $ttl > 0
				? (bool) $this->client->setex( $this->prefix . $key, $ttl, $encoded )
				: (bool) $this->client->set( $this->prefix . $key, $encoded );

			if ( $res ) {
				++$this->stats['sets'];
			} else {
				++$this->stats['errors'];
			}
			return $res;
		} catch ( \Throwable ) {
			++$this->stats['errors'];
			return false;
		}
	}

	/**
	 * {@inheritDoc}
	 */
	public function delete( string $key ): bool {
		if ( null === $this->client ) {
			return false;
		}

		try {
			if ( false === $this->client->del( $this->prefix . $key ) ) {
				return false;
			}
			++$this->stats['deletes'];
			return true;
		} catch ( \Throwable ) {
			++$this->stats['errors'];
			return false;
		}
	}

	/**
	 * {@inheritDoc}
	 */
	public function has( string $key ): bool {
		if ( null === $this->client ) {
			return false;
		}

		try {
			return (bool) $this->client->exists( $this->prefix . $key );
		} catch ( \Throwable ) {
			return false;
		}
	}

	/**
	 * {@inheritDoc}
	 */
	public function clear(): bool {
		if ( null === $this->client ) {
			return false;
		}

		try {
			foreach ( $this->key_batches() as $keys ) {
				if ( false === $this->client->del( $keys ) ) {
					return false;
				}
			}
			return true;
		} catch ( \Throwable ) {
			return false;
		}
	}

	/**
	 * Iterate over this installation's keys in the configured Redis database.
	 *
	 * @return \Generator<int, array<int, string>>
	 */
	private function key_batches(): \Generator {
		$cursor = null;
		$this->client->clearLastError();
		do {
			$keys = $this->client->scan( $cursor, $this->prefix . '*', 256 );
			if ( false === $keys && null !== $this->client->getLastError() ) {
				throw new \RedisException( 'Could not scan cache keys.' );
			}
			if ( ! empty( $keys ) ) {
				yield $keys;
			}
		} while ( 0 !== $cursor && null !== $cursor );
	}

	/**
	 * {@inheritDoc}
	 */
	public function get_driver_name(): string {
		return 'redis';
	}

	/**
	 * {@inheritDoc}
	 */
	public function get_stats(): array {
		$info  = null;
		$count = null;
		if ( null !== $this->client ) {
			try {
				$info  = $this->client->info( 'server' );
				$count = 0;
				foreach ( $this->key_batches() as $keys ) {
					$count += count( $keys );
				}
			} catch ( \Throwable ) {
				$count = null;
			}
		}

		return array_merge(
			array(
				'driver'     => 'redis',
				'available'  => $this->is_available(),
				'enabled'    => true,
				'host'       => ! empty( $this->config[ Constants::REDIS_HOST ] ) ? (string) $this->config[ Constants::REDIS_HOST ] : '127.0.0.1',
				'port'       => ! empty( $this->config[ Constants::REDIS_PORT ] ) ? (int) $this->config[ Constants::REDIS_PORT ] : Constants::DEFAULT_REDIS_PORT,
				'redis_info' => $info,
				'items'      => $count,
			),
			$this->stats
		);
	}

	/**
	 * {@inheritDoc}
	 */
	public function is_available(): bool {
		return null !== $this->client;
	}
}
