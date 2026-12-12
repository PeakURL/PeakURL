<?php
/**
 * Link destination health check background job.
 *
 * @package PeakURL\Features\Links\Jobs
 * @since 1.7.0
 */

declare(strict_types=1);

namespace PeakURL\Features\Links\Jobs;

use PeakURL\Core\Scheduler\ExecutionContext;
use PeakURL\Core\Scheduler\ExecutionResult;
use PeakURL\Services\License\Registration;
use PeakURL\Core\Scheduler\JobHandlerInterface;
use PeakURL\Features\Links\Health\Checker;
use PeakURL\Features\Webhooks\Service as WebhooksService;
use PeakURL\Services\Database\PeakURL_DB;
use PeakURL\Utils\Date;

// If this file is called directly, abort.
if ( ! defined( 'ABSPATH' ) ) {
	exit( 'Direct access forbidden.' );
}

/**
 * LinkHealthCheckJob — samples active link destinations and tests reachability with rotating coverage.
 *
 * Enforces strict SSRF protections: blocks internal network targets, private IP
 * ranges (RFC 1918), loopback (127.0.0.1/::1), and cloud metadata services
 * (169.254.169.254).
 *
 * @since 1.7.0
 */
class LinkHealthCheckJob implements JobHandlerInterface {

	/**
	 * Default batch size of links to fetch per query.
	 *
	 * @since 1.7.1
	 */
	public const DEFAULT_BATCH_SIZE = 25;

	/**
	 * Default safeguard ceiling on total links processed in a single execution sweep.
	 *
	 * @since 1.7.1
	 */
	public const DEFAULT_MAX_LINKS_PER_RUN = 5000;

	/**
	 * Default safeguard ceiling on total execution time in seconds (10 minutes).
	 *
	 * @since 1.7.1
	 */
	public const DEFAULT_MAX_EXECUTION_SECONDS = 600;

	/**
	 * Database wrapper.
	 *
	 * @var PeakURL_DB
	 * @since 1.7.0
	 */
	private PeakURL_DB $db;

	/**
	 * Maximum number of links to fetch per batch query.
	 *
	 * @var int
	 * @since 1.7.0
	 */
	private int $batch_limit;

	/**
	 * Destination health checker service.
	 *
	 * @var Checker
	 * @since 1.7.1
	 */
	private Checker $checker;

	/**
	 * Webhooks domain service.
	 *
	 * @var WebhooksService
	 * @since 1.7.1
	 */
	private WebhooksService $webhooks_service;

	/**
	 * Maximum number of links to process across all batches in a single run.
	 *
	 * @var int
	 * @since 1.7.1
	 */
	private int $max_links_per_run;

	/**
	 * Maximum elapsed execution time budget in seconds before stopping cleanly.
	 *
	 * @var int
	 * @since 1.7.1
	 */
	private int $max_execution_seconds;

	/**
	 * Create a new link health check job.
	 *
	 * @param PeakURL_DB      $db               Database wrapper.
	 * @param Checker         $checker          Shared destination health checker.
	 * @param int             $batch_limit      Number of links to fetch per batch (default 25).
	 * @param WebhooksService $webhooks_service Webhooks domain service.
	 * @since 1.7.0
	 */
	public function __construct(
		PeakURL_DB $db,
		Checker $checker,
		int $batch_limit,
		WebhooksService $webhooks_service,
		private Registration $registration
	) {
		$this->db                    = $db;
		$this->checker               = $checker;
		$this->batch_limit           = max( 1, min( 100, $batch_limit ) );
		$this->webhooks_service      = $webhooks_service;
		$this->max_links_per_run     = self::DEFAULT_MAX_LINKS_PER_RUN;
		$this->max_execution_seconds = self::DEFAULT_MAX_EXECUTION_SECONDS;
	}

	/**
	 * Set safeguard ceiling on total links processed per execution sweep.
	 *
	 * @param int $max Maximum links (clamped to minimum 1).
	 * @return self
	 * @since 1.7.1
	 */
	public function set_max_links_per_run( int $max ): self {
		$this->max_links_per_run = max( 1, $max );
		return $this;
	}

	/**
	 * Set safeguard budget on execution time in seconds.
	 *
	 * @param int $seconds Maximum seconds (0 to disable).
	 * @return self
	 * @since 1.7.1
	 */
	public function set_max_execution_seconds( int $seconds ): self {
		$this->max_execution_seconds = max( 0, $seconds );
		return $this;
	}

	/**
	 * {@inheritDoc}
	 */
	public function execute( ExecutionContext $context ): ExecutionResult {
		if ( ! $this->registration->is_registered() ) {
			return ExecutionResult::skipped( __( 'Link health monitoring requires registration.', 'peakurl' ) );
		}
		$link_id = self::parse_link_id( $context );

		if ( '' !== $link_id ) {
			return $this->execute_targeted( $link_id );
		}

		return $this->execute_sweep( $context );
	}

	/**
	 * Execute scheduled rotating health check sweep across active links.
	 *
	 * Iterates through active links in bounded batches until all active links have
	 * been checked or an execution safeguard (max links or time budget) is reached.
	 *
	 * Rotating ordering prioritizes never-checked links first (checked_at IS NULL),
	 * followed by oldest checked_at, with deterministic tie-breaking.
	 *
	 * @param ExecutionContext $context Job execution context.
	 * @return ExecutionResult Execution outcome.
	 * @since 1.7.1
	 */
	private function execute_sweep( ExecutionContext $context ): ExecutionResult {
		$sweep_start      = $context->get_started_at();
		$start_time_float = microtime( true );

		$category_counts = array(
			'healthy'       => 0,
			'slow'          => 0,
			'http_error'    => 0,
			'dns_error'     => 0,
			'tls_error'     => 0,
			'timeout'       => 0,
			'unreachable'   => 0,
			'redirect_loop' => 0,
			'ssrf_blocked'  => 0,
		);

		$checked_count        = 0;
		$persistence_failures = 0;
		$batch_count          = 0;
		$processed_ids        = array();
		$unupdated_ids        = array();
		$sweep_completed      = true;
		$safeguard_reason     = null;

		while ( true ) {
			// Check execution safeguards before querying next batch.
			if ( $checked_count >= $this->max_links_per_run ) {
				$sweep_completed  = false;
				$safeguard_reason = 'max_links_reached';
				break;
			}

			if ( $this->max_execution_seconds > 0 && ( microtime( true ) - $start_time_float ) >= $this->max_execution_seconds ) {
				$sweep_completed  = false;
				$safeguard_reason = 'time_budget_exhausted';
				break;
			}

			$remaining_allowed = $this->max_links_per_run - $checked_count;
			$fetch_limit       = min( $this->batch_limit, $remaining_allowed );

			// Fetch next batch of active links needing health check.
			// Any link successfully updated in this sweep has checked_at >= sweep_start.
			$sql = 'SELECT u.id, u.destination_url
				FROM urls u
				LEFT JOIN link_health AS link_health ON link_health.link_id = u.id
				WHERE u.status = :active_status
					AND (link_health.checked_at IS NULL OR link_health.checked_at < :sweep_start)';

			$params = array(
				'active_status' => 'active',
				'sweep_start'   => $sweep_start,
			);

			if ( ! empty( $unupdated_ids ) ) {
				$placeholders = array();
				$idx          = 0;
				foreach ( array_keys( $unupdated_ids ) as $unupdated_id ) {
					$key            = 'unup_' . $idx++;
					$placeholders[] = ':' . $key;
					$params[ $key ] = $unupdated_id;
				}
				$sql .= ' AND u.id NOT IN (' . implode( ', ', $placeholders ) . ')';
			}

			$sql .= ' ORDER BY
				CASE WHEN link_health.checked_at IS NULL THEN 0 ELSE 1 END ASC,
				link_health.checked_at ASC,
				u.updated_at ASC,
				u.id ASC
				LIMIT ' . (int) $fetch_limit;

			$links = $this->db->get_results( $sql, $params );

			if ( empty( $links ) || ! is_array( $links ) ) {
				// No more links match criteria; complete sweep has finished.
				break;
			}

			++$batch_count;
			$batch_processed_new = false;

			foreach ( $links as $link ) {
				$link_id  = (string) ( $link['id'] ?? '' );
				$dest_url = trim( (string) ( $link['destination_url'] ?? '' ) );

				if ( '' === $link_id ) {
					continue;
				}

				if ( isset( $processed_ids[ $link_id ] ) ) {
					continue;
				}

				// Check time safeguard before processing link.
				if ( $this->max_execution_seconds > 0 && ( microtime( true ) - $start_time_float ) >= $this->max_execution_seconds ) {
					$sweep_completed  = false;
					$safeguard_reason = 'time_budget_exhausted';
					break 2;
				}

				// Check max links safeguard before processing link.
				if ( $checked_count >= $this->max_links_per_run ) {
					$sweep_completed  = false;
					$safeguard_reason = 'max_links_reached';
					break 2;
				}

				$processed_ids[ $link_id ] = true;
				$batch_processed_new       = true;

				if ( ! $this->registration->is_registered() ) {
					return ExecutionResult::skipped( __( 'Link health monitoring requires registration.', 'peakurl' ) );
				}
				$result = $this->checker->check( $dest_url );
				$status = (string) $result['status'];

				$skip_reason = null;
				$outcome     = $this->record_health_snapshot_and_dispatch( $link, $dest_url, $result, $skip_reason );

				if ( 'failed' === $outcome ) {
					++$persistence_failures;
					$unupdated_ids[ $link_id ] = true;
					continue;
				}

				if ( 'skipped' === $outcome ) {
					$unupdated_ids[ $link_id ] = true;
					continue;
				}

				++$checked_count;
				if ( isset( $category_counts[ $status ] ) ) {
					++$category_counts[ $status ];
				} else {
					++$category_counts['unreachable'];
				}
			}

			if ( ! $batch_processed_new ) {
				break;
			}
		}

		$total_attempted = count( $processed_ids );

		// If a safeguard was hit, verify whether any active links actually remain unchecked.
		if ( ! $sweep_completed || null !== $safeguard_reason ) {
			$remaining_sql = 'SELECT u.id
				FROM urls u
				LEFT JOIN link_health AS link_health ON link_health.link_id = u.id
				WHERE u.status = :active_status
					AND (link_health.checked_at IS NULL OR link_health.checked_at < :sweep_start)';

			$rem_params = array(
				'active_status' => 'active',
				'sweep_start'   => $sweep_start,
			);

			if ( ! empty( $unupdated_ids ) ) {
				$placeholders = array();
				$idx          = 0;
				foreach ( array_keys( $unupdated_ids ) as $unupdated_id ) {
					$key                = 'rem_unup_' . $idx++;
					$placeholders[]     = ':' . $key;
					$rem_params[ $key ] = $unupdated_id;
				}
				$remaining_sql .= ' AND u.id NOT IN (' . implode( ', ', $placeholders ) . ')';
			}

			$remaining_sql  .= ' LIMIT 1';
			$remaining_rows  = $this->db->get_results( $remaining_sql, $rem_params );
			$has_remaining   = ! empty( $remaining_rows ) && is_array( $remaining_rows );
			$sweep_completed = ! $has_remaining;
		}

		if ( 0 === $checked_count && 0 === $persistence_failures ) {
			return ExecutionResult::success(
				__( 'No active links available for health check.', 'peakurl' ),
				array(
					'checked'             => 0,
					'completed'           => true,
					'sweepCompleted'      => true,
					'batches'             => 0,
					'persistenceFailures' => 0,
					'healthy'             => 0,
					'slow'                => 0,
					'httpError'           => 0,
					'dnsError'            => 0,
					'tlsError'            => 0,
					'timeout'             => 0,
					'unreachable'         => 0,
					'redirectLoop'        => 0,
					'blockedSsrf'         => 0,
				)
			);
		}

		if ( $persistence_failures === $total_attempted && $total_attempted > 0 && 0 === $checked_count ) {
			return ExecutionResult::failure(
				sprintf(
					/* translators: %d: count of links */
					__( 'Failed to record health snapshots for all %d checked links.', 'peakurl' ),
					$total_attempted
				)
			);
		}

		$breakdown = $this->format_category_breakdown( $category_counts );

		if ( $sweep_completed ) {
			$message = sprintf(
				/* translators: 1: total links, 2: category breakdown string. */
				_n(
					'Daily link health sweep completed for %1$d link: %2$s.',
					'Daily link health sweep completed for %1$d links: %2$s.',
					$checked_count,
					'peakurl'
				),
				$checked_count,
				$breakdown
			);
		} else {
			$message = sprintf(
				/* translators: 1: checked count, 2: category breakdown string. */
				_n(
					'Daily link health check processed %1$d link (sweep paused by execution safeguard): %2$s.',
					'Daily link health check processed %1$d links (sweep paused by execution safeguard): %2$s.',
					$checked_count,
					'peakurl'
				),
				$checked_count,
				$breakdown
			);
		}

		if ( $persistence_failures > 0 ) {
			$message .= ' ' . sprintf(
				/* translators: %d: count of persistence failures */
				__( '(%d persistence failures)', 'peakurl' ),
				$persistence_failures
			);
		}

		return ExecutionResult::success(
			$message,
			array(
				'checked'             => $checked_count,
				'completed'           => $sweep_completed,
				'sweepCompleted'      => $sweep_completed,
				'batches'             => $batch_count,
				'persistenceFailures' => $persistence_failures,
				'healthy'             => $category_counts['healthy'],
				'slow'                => $category_counts['slow'],
				'httpError'           => $category_counts['http_error'],
				'dnsError'            => $category_counts['dns_error'],
				'tlsError'            => $category_counts['tls_error'],
				'timeout'             => $category_counts['timeout'],
				'unreachable'         => $category_counts['unreachable'],
				'redirectLoop'        => $category_counts['redirect_loop'],
				'blockedSsrf'         => $category_counts['ssrf_blocked'],
			)
		);
	}

	/**
	 * Format human-readable category count breakdown string.
	 *
	 * @param array<string, int> $counts Category counts.
	 * @return string Formatted breakdown string.
	 * @since 1.7.1
	 */
	private function format_category_breakdown( array $counts ): string {
		$parts = array();

		if ( $counts['healthy'] > 0 ) {
			$parts[] = sprintf(
				/* translators: %d is count. */
				__( '%d healthy', 'peakurl' ),
				$counts['healthy']
			);
		}

		if ( $counts['slow'] > 0 ) {
			$parts[] = sprintf(
				/* translators: %d is count. */
				__( '%d slow', 'peakurl' ),
				$counts['slow']
			);
		}

		if ( $counts['http_error'] > 0 ) {
			$parts[] = sprintf(
				/* translators: %d is count. */
				_n( '%d HTTP error', '%d HTTP errors', $counts['http_error'], 'peakurl' ),
				$counts['http_error']
			);
		}

		if ( $counts['dns_error'] > 0 ) {
			$parts[] = sprintf(
				/* translators: %d is count. */
				_n( '%d DNS error', '%d DNS errors', $counts['dns_error'], 'peakurl' ),
				$counts['dns_error']
			);
		}

		if ( $counts['tls_error'] > 0 ) {
			$parts[] = sprintf(
				/* translators: %d is count. */
				_n( '%d TLS error', '%d TLS errors', $counts['tls_error'], 'peakurl' ),
				$counts['tls_error']
			);
		}

		if ( $counts['timeout'] > 0 ) {
			$parts[] = sprintf(
				/* translators: %d is count. */
				_n( '%d timeout', '%d timeouts', $counts['timeout'], 'peakurl' ),
				$counts['timeout']
			);
		}

		if ( $counts['unreachable'] > 0 ) {
			$parts[] = sprintf(
				/* translators: %d is count. */
				__( '%d unreachable', 'peakurl' ),
				$counts['unreachable']
			);
		}

		if ( $counts['redirect_loop'] > 0 ) {
			$parts[] = sprintf(
				/* translators: %d is count. */
				_n( '%d redirect loop', '%d redirect loops', $counts['redirect_loop'], 'peakurl' ),
				$counts['redirect_loop']
			);
		}

		if ( $counts['ssrf_blocked'] > 0 ) {
			$parts[] = sprintf(
				/* translators: %d is count. */
				__( '%d blocked', 'peakurl' ),
				$counts['ssrf_blocked']
			);
		}

		if ( empty( $parts ) ) {
			return __( '0 checked', 'peakurl' );
		}

		return implode( ', ', $parts );
	}

	/**
	 * Parse the canonical link ID from an execution context or targeted job identifier.
	 *
	 * Supports formats:
	 * - Context with $payload['link_id']
	 * - peakurl_link_health_check:<link_id>
	 * - peakurl_link_health_check:<link_id>:next
	 *
	 * @param ExecutionContext|string $source Context or job ID string.
	 * @return string Link identifier or empty string if not targeted.
	 * @since 1.7.1
	 */
	public static function parse_link_id( $source ): string {
		if ( $source instanceof ExecutionContext ) {
			$payload = $source->get_payload();
			if ( ! empty( $payload['link_id'] ) && is_string( $payload['link_id'] ) ) {
				$raw_id = trim( $payload['link_id'] );
				if ( str_contains( $raw_id, ':' ) ) {
					$parts = explode( ':', $raw_id );
					return trim( $parts[0] );
				}
				return $raw_id;
			}
			$source = $source->get_job_id();
		}

		$job_id = is_string( $source ) ? trim( $source ) : '';
		if ( ! str_contains( $job_id, ':' ) ) {
			return '';
		}

		$parts = explode( ':', $job_id );
		if ( count( $parts ) >= 2 && 'peakurl_link_health_check' === $parts[0] ) {
			return trim( $parts[1] );
		}

		return '';
	}

	/**
	 * Execute targeted destination health check for a single link.
	 *
	 * Authoritatively loads the current destination URL from the urls table
	 * at execution time. Skips safely without error if the link has been
	 * deleted or is not active. If the destination changed while the check was
	 * running, discards the stale result and skips safely.
	 *
	 * @param string $link_id Link identifier.
	 * @return ExecutionResult Execution outcome.
	 * @since 1.7.1
	 */
	public function execute_targeted( string $link_id ): ExecutionResult {
		$link_id = trim( $link_id );
		if ( '' === $link_id ) {
			return ExecutionResult::skipped( 'Empty link identifier.' );
		}

		$link = $this->db->get_row_by( 'urls', array( 'id' => $link_id ) );

		if ( empty( $link ) ) {
			return ExecutionResult::skipped(
				sprintf( 'Link [%s] was deleted before health check could execute.', $link_id )
			);
		}

		if ( 'active' !== (string) ( $link['status'] ?? '' ) ) {
			return ExecutionResult::skipped(
				sprintf( 'Link [%s] is not active (status: %s).', $link_id, (string) ( $link['status'] ?? 'unknown' ) )
			);
		}

		$dest_url = trim( (string) ( $link['destination_url'] ?? '' ) );
		if ( '' === $dest_url ) {
			return ExecutionResult::skipped(
				sprintf( 'Link [%s] has an empty destination URL.', $link_id )
			);
		}

		if ( ! $this->registration->is_registered() ) {
			return ExecutionResult::skipped( __( 'Link health monitoring requires registration.', 'peakurl' ) );
		}
		$result      = $this->checker->check( $dest_url );
		$skip_reason = null;

		$outcome = $this->record_health_snapshot_and_dispatch( $link, $dest_url, $result, $skip_reason );

		if ( 'skipped' === $outcome ) {
			return ExecutionResult::skipped(
				$skip_reason ?? sprintf( 'Target link [%s] check was skipped.', $link_id )
			);
		}

		if ( 'failed' === $outcome ) {
			return ExecutionResult::failure(
				$skip_reason ?? sprintf( 'Failed to persist health snapshot for link [%s].', $link_id )
			);
		}

		$status = (string) $result['status'];

		return ExecutionResult::success(
			sprintf( 'Destination health check completed for link [%s]: %s.', $link_id, $status ),
			array(
				'linkId'         => $link_id,
				'status'         => $status,
				'responseCode'   => $result['response_code'],
				'responseTimeMs' => $result['response_time_ms'],
			)
		);
	}

	/**
	 * Persist a health check snapshot and dispatch associated webhook events.
	 *
	 * Performs authoritative stale checks before persisting. If the link was deleted,
	 * deactivated, or had its destination changed during probe execution, the result
	 * is safely discarded with zero webhook events emitted.
	 *
	 * @param array<string, mixed> $link        Initial link database row.
	 * @param string               $dest_url    Destination URL that was probed.
	 * @param array<string, mixed> $result      Inspection outcome from Checker.
	 * @param string|null          $skip_reason Output skip or failure reason.
	 * @return string Outcome: 'persisted', 'skipped', or 'failed'.
	 * @since 1.7.1
	 */
	private function record_health_snapshot_and_dispatch(
		array $link,
		string $dest_url,
		array $result,
		?string &$skip_reason = null
	): string {
		if ( ! $this->registration->is_registered() ) {
			$skip_reason = __( 'Link health monitoring requires registration.', 'peakurl' );
			return 'skipped';
		}

		$link_id = (string) ( $link['id'] ?? '' );
		if ( '' === $link_id ) {
			$skip_reason = 'Empty link identifier.';
			return 'skipped';
		}

		// 1. Re-read authoritative link row to ensure destination did not change and link remains active.
		try {
			$current_link = $this->db->get_row_by( 'urls', array( 'id' => $link_id ) );
		} catch ( \Throwable $e ) {
			$skip_reason = sprintf( 'Database read failure checking authoritative link state for [%s]: %s', $link_id, $e->getMessage() );
			return 'failed';
		}

		if ( empty( $current_link ) || 'active' !== (string) ( $current_link['status'] ?? '' ) ) {
			$skip_reason = sprintf( 'Link [%s] was deleted or deactivated while health check was running; result discarded.', $link_id );
			return 'skipped';
		}

		$current_destination = trim( (string) ( $current_link['destination_url'] ?? '' ) );
		if ( $current_destination !== $dest_url ) {
			$skip_reason = sprintf( 'Destination changed while health check was running for link [%s]; result discarded.', $link_id );
			return 'skipped';
		}

		// 2. Capture previous link_health snapshot before upserting new record.
		// Fail closed: if reading previous snapshot fails/throws, do not persist or dispatch.
		$previous_health = null;
		try {
			$previous_health = $this->db->get_row_by( 'link_health', array( 'link_id' => $link_id ) );
		} catch ( \Throwable $e ) {
			$skip_reason = sprintf( 'Failed reading previous health snapshot for link [%s]: %s', $link_id, $e->getMessage() );
			return 'failed';
		}

		$status = (string) $result['status'];
		$now    = Date::now();

		$health_data = array(
			'link_id'          => $link_id,
			'status'           => $status,
			'checked_at'       => $now,
			'response_code'    => $result['response_code'],
			'response_time_ms' => $result['response_time_ms'],
			'error_message'    => $result['error_message'],
			'redirect_count'   => (int) ( $result['redirect_count'] ?? 0 ),
			'created_at'       => $now,
			'updated_at'       => $now,
		);

		try {
			$upserted = $this->db->upsert(
				'link_health',
				$health_data,
				array(
					'status',
					'checked_at',
					'response_code',
					'response_time_ms',
					'error_message',
					'redirect_count',
					'updated_at',
				)
			);

			if ( false === $upserted || ! is_int( $upserted ) || $upserted < 0 ) {
				$skip_reason = sprintf( 'Failed upserting health snapshot for link [%s].', $link_id );
				return 'failed';
			}

			// 3. Dispatch webhook events only after successful persistence.
			$this->webhooks_service->dispatch_link_health_check(
				$current_link,
				$health_data,
				is_array( $previous_health ) ? $previous_health : null
			);

			return 'persisted';
		} catch ( \Throwable $e ) {
			$skip_reason = sprintf( 'Exception persisting health snapshot for link [%s]: %s', $link_id, $e->getMessage() );
			return 'failed';
		}
	}
}
