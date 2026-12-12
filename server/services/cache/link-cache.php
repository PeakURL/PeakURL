<?php
/**
 * Cache policy for public short-code and alias lookups.
 *
 * @package PeakURL\Services\Cache
 */

declare(strict_types=1);

namespace PeakURL\Services\Cache;

use PeakURL\Api\SettingsApi;
use PeakURL\Core\Config\Constants;
use PeakURL\Services\Cache\Drivers\NullCache;
use PeakURL\Utils\Date;

if ( ! defined( 'ABSPATH' ) ) {
	exit( 'Direct access forbidden.' );
}

final class LinkCache {

	private readonly int $positive_ttl;
	private readonly int $negative_ttl;

	/** @var array<string, string> Per-bucket invalidation tokens observed at the start of this request. */
	private array $revisions;

	/**
	 * @param CacheInterface            $driver   Active cache driver.
	 * @param SettingsApi|null          $settings Persisted settings shared by all backends.
	 * @param array<string, mixed>|null $options Options already loaded at bootstrap.
	 */
	public function __construct(
		private CacheInterface $driver,
		private ?SettingsApi $settings,
		?array $options = null
	) {
		$options          ??= $settings?->get_options(
			array( Constants::SETTING_CACHE_DEFAULT_TTL, Constants::SETTING_CACHE_NEGATIVE_TTL, ...self::revision_keys() )
		) ?? array();
		$this->positive_ttl = (int) ( $options[ Constants::SETTING_CACHE_DEFAULT_TTL ] ?? Constants::CACHE_LINK_TTL );
		$this->negative_ttl = (int) ( $options[ Constants::SETTING_CACHE_NEGATIVE_TTL ] ?? Constants::CACHE_NEGATIVE_TTL );
		$this->revisions    = array_intersect_key( $options, array_flip( self::revision_keys() ) );
	}

	/**
	 * Keep a bounded set of revision tokens in the existing settings table.
	 * Each mutation invalidates only the buckets containing its old and new identifiers.
	 * Tokens survive driver outages and late writes from requests with an older snapshot.
	 *
	 * @return string[] Setting names read together with the dashboard cache options.
	 */
	public static function revision_keys(): array {
		return array_map( static fn( string $digit ): string => 'cache_link_revision_' . $digit, str_split( '0123456789abcdef' ) );
	}

	/** @param string $identifier Case-sensitive public code or alias. */
	private static function revision_key( string $identifier ): string {
		return 'cache_link_revision_' . hash( 'sha256', $identifier )[0];
	}

	/**
	 * Use one cache entry for either a row or a short-lived miss.
	 *
	 * @param string   $identifier Case-sensitive public code or alias.
	 * @param callable $load       Authoritative database lookup.
	 */
	public function lookup( string $identifier, callable $load ): ?array {
		if ( $this->driver instanceof NullCache || ( $this->positive_ttl <= 0 && $this->negative_ttl <= 0 ) ) {
			return $load();
		}
		$key      = CacheKey::link_lookup( $identifier );
		$revision = ( $this->revisions[ self::revision_key( $identifier ) ] ?? '' ) . ':' . $this->positive_ttl . ':' . $this->negative_ttl;
		$entry    = $this->driver->get( $key );
		if ( is_array( $entry ) && ( $entry['revision'] ?? null ) === $revision && array_key_exists( 'row', $entry ) ) {
			return $entry['row'];
		}

		$row = $load();
		$ttl = null === $row ? $this->negative_ttl : $this->positive_ttl;
		if ( ! empty( $row['expires_at'] ) ) {
			$ttl = min( $ttl, strtotime( $row['expires_at'] . ' UTC' ) - time() );
		}
		if ( $ttl > 0 ) {
			$this->driver->set(
				$key,
				array(
					'revision' => $revision,
					'row'      => $row,
				),
				$ttl
			);
		}
		return $row;
	}

	/**
	 * Invalidate public identifiers after their database mutation commits.
	 *
	 * @param array|string ...$links Rows or individual public identifiers.
	 */
	public function invalidate( array|string ...$links ): void {
		$identifiers = array();
		foreach ( $links as $link ) {
			foreach ( is_string( $link ) ? array( $link ) : array( $link['short_code'] ?? '', $link['alias'] ?? '' ) as $identifier ) {
				if ( '' !== $identifier && null !== $identifier ) {
					$identifiers[] = $identifier;
				}
			}
		}

		$identifiers = array_unique( $identifiers );
		if ( null !== $this->settings ) {
			foreach ( array_unique( array_map( self::revision_key( ... ), $identifiers ) ) as $key ) {
				$revision = bin2hex( random_bytes( 12 ) );
				$this->settings->update_option( $key, $revision, Date::now() );
				$this->revisions[ $key ] = $revision;
			}
		}
		foreach ( $identifiers as $identifier ) {
			$this->driver->delete( CacheKey::link_lookup( $identifier ) );
		}
	}
}
