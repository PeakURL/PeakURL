<?php
/**
 * Central background job scheduler.
 *
 * @package PeakURL\Core\Scheduler
 * @since 1.7.0
 */

declare(strict_types=1);

namespace PeakURL\Core\Scheduler;

use PeakURL\Api\SettingsApi;
use PeakURL\Core\Config\Constants;
use PeakURL\Database\SchedulerRepository;
use PeakURL\Utils\Date;
use PeakURL\Utils\Str;

// If this file is called directly, abort.
if ( ! defined( 'ABSPATH' ) ) {
	exit( 'Direct access forbidden.' );
}

/**
 * Scheduler — central orchestrator for background jobs and cron execution.
 *
 * Coordinates job registry discovery, atomic database claiming, process-level
 * concurrency safety, execution lifecycle, bounded exponential backoff retries,
 * catch-up handling, and persistent execution history.
 *
 * @since 1.7.0
 */
class Scheduler {

	/**
	 * Job registry instance.
	 *
	 * @var JobRegistry
	 * @since 1.7.0
	 */
	private JobRegistry $registry;

	/**
	 * Persistence repository instance.
	 *
	 * @var SchedulerRepository
	 * @since 1.7.0
	 */
	private SchedulerRepository $repository;

	/**
	 * Optional logger callback for CLI/worker progress output.
	 *
	 * @var callable|null
	 * @since 1.7.0
	 */
	private $logger;

	/**
	 * Settings API instance.
	 *
	 * @var SettingsApi|null
	 * @since 1.7.0
	 */
	private ?SettingsApi $settings_api;

	/**
	 * Configured retention days fallback/override.
	 *
	 * @var int
	 * @since 1.7.0
	 */
	private int $retention_days;

	/**
	 * Create a new Scheduler instance.
	 *
	 * @param JobRegistry         $registry       Job registry.
	 * @param SchedulerRepository $repository     Persistence repository.
	 * @param callable|null       $logger         Optional logging callback.
	 * @param SettingsApi|null    $settings_api   Optional settings API for retention persistence.
	 * @param int|null            $retention_days Optional retention days override.
	 * @since 1.7.0
	 */
	public function __construct(
		JobRegistry $registry,
		SchedulerRepository $repository,
		?callable $logger = null,
		?SettingsApi $settings_api = null,
		?int $retention_days = null
	) {
		$this->registry     = $registry;
		$this->repository   = $repository;
		$this->logger       = $logger;
		$this->settings_api = $settings_api;

		$this->retention_days = max( 0, $retention_days ?? Constants::DEFAULT_CRON_HISTORY_RETENTION_DAYS );
	}

	/**
	 * Synchronize registered job definitions with the database.
	 *
	 * @return void
	 * @since 1.7.0
	 */
	public function sync(): void {
		$this->repository->sync_registered_jobs( $this->registry->all() );
	}

	/**
	 * Execute all background jobs that are currently due or have expired claims.
	 *
	 * Individual job failures are isolated and logged; one failing job will
	 * never prevent subsequent due jobs from executing.
	 *
	 * @param string|null $now Optional MySQL datetime timestamp override.
	 * @param string[] $deferred_jobs Due jobs left for the next eligible request or CLI worker.
	 * @param bool $background Whether a CLI or detached worker is running the schedule.
	 * @return array<string, array<string, mixed>> Execution summary keyed by job ID.
	 * @since 1.7.0
	 */
	public function run_due_jobs( ?string $now = null, array $deferred_jobs = array(), bool $background = false ): array {
		$this->sync();

		$due_rows = $this->repository->get_due_jobs( $now );
		$outcomes = array();

		foreach ( $due_rows as $due_job_row ) {
			$job_id = (string) ( $due_job_row['id'] ?? '' );
			if ( '' === $job_id || in_array( $job_id, $deferred_jobs, true ) ) {
				continue;
			}

			$definition = $this->registry->get( $job_id );
			if ( null === $definition ) {
				$this->log( sprintf( 'Skipping unregistered job row: %s', $job_id ) );
				continue;
			}

			if ( $definition->system_managed && ( ! $background || $definition->get_id() !== $job_id ) ) {
				continue;
			}

			try {
				$execution_result = $this->execute_job( $definition, $job_id, false, $now );
			} catch ( \Throwable $exception ) {
				$this->log( sprintf( 'Could not process job [%s]: %s', $job_id, $exception->getMessage() ) );
				$execution_result = ExecutionResult::failure( $exception->getMessage() );
			}

			$outcomes[ $job_id ] = array(
				'status'  => $execution_result->get_status(),
				'summary' => $execution_result->get_summary(),
				'error'   => $execution_result->get_error(),
			);
		}

		try {
			$this->prune_history();
		} catch ( \Throwable $exception ) {
			$this->log( sprintf( 'Execution history pruning failed: %s', $exception->getMessage() ) );
		}

		return $outcomes;
	}

	/**
	 * Run a specific job immediately by ID (for manual dashboard run-now and targeted execution).
	 *
	 * Validates the job ID against the registry, rejects unknown IDs safely,
	 * respects exclusive process locking, and writes execution history.
	 *
	 * @param string      $job_id Unique job identifier.
	 * @param bool        $force  True to bypass due timestamp check.
	 * @param string|null $now    Optional MySQL datetime timestamp override.
	 * @return ExecutionResult Execution result outcome.
	 *
	 * @throws \InvalidArgumentException When the job ID is not registered.
	 * @since 1.7.0
	 */
	public function run_job( string $job_id, bool $force = true, ?string $now = null, array $payload = array() ): ExecutionResult {
		$target_id = $job_id;
		if ( ! empty( $payload['link_id'] ) && ! str_contains( $job_id, ':' ) ) {
			$target_id = $job_id . ':' . (string) $payload['link_id'];
		}

		$definition = $this->registry->get( $target_id );

		if ( null === $definition ) {
			throw new \InvalidArgumentException(
				sprintf( 'Unknown background job identifier: %s', $target_id )
			);
		}
		$this->require_configurable_job( $definition );

		if ( $target_id === $definition->get_id() ) {
			$this->repository->sync_registered_jobs( array( $definition ) );
		}
		return $this->execute_job( $definition, $target_id, $force, $now, $payload );
	}

	/**
	 * Enqueue a one-off background job for asynchronous execution.
	 *
	 * Supports targeted execution with optional payload data (e.g. ['link_id' => $id]).
	 * If the job identifier or payload defines a target, constructs a colon-delimited
	 * identifier (e.g. 'job_id:target_id') for atomic per-target deduplication.
	 *
	 * @param string               $job_id  Job identifier or base_id:target_id.
	 * @param array<string, mixed> $payload Optional context payload (e.g. ['link_id' => 'xyz']).
	 * @param string|null          $run_at  Optional execution timestamp (defaults to now).
	 * @return string The enqueued job ID.
	 *
	 * @throws \InvalidArgumentException When the job ID cannot be resolved by JobRegistry.
	 * @since 1.7.1
	 */
	public function enqueue_job( string $job_id, array $payload = array(), ?string $run_at = null ): string {
		$target_id = $job_id;
		if ( ! empty( $payload['link_id'] ) && ! str_contains( $job_id, ':' ) ) {
			$target_id = $job_id . ':' . (string) $payload['link_id'];
		}

		$definition = $this->registry->get( $target_id );
		if ( null === $definition ) {
			throw new \InvalidArgumentException(
				sprintf( 'Unknown background job identifier: %s', $target_id )
			);
		}
		$this->require_configurable_job( $definition );

		$retry = $definition->get_retry_policy();
		$title = $definition->get_title();
		if ( str_contains( $target_id, ':' ) ) {
			$parts  = explode( ':', $target_id, 2 );
			$title .= ' (' . $parts[1] . ')';
		}

		return $this->repository->enqueue_job(
			$target_id,
			$title,
			0,
			$run_at,
			$retry->get_max_attempts(),
			$retry->get_initial_delay()
		);
	}

	/**
	 * Determine whether a background job exists in registry or in persisted cron_jobs.
	 *
	 * @param string $job_id Job identifier.
	 * @return bool True if registered or persisted.
	 * @since 1.7.1
	 */
	public function has_job( string $job_id ): bool {
		if ( $this->registry->has( $job_id ) ) {
			return true;
		}

		return null !== $this->repository->get_job( $job_id );
	}

	/**
	 * Retrieve a persisted background job row by ID.
	 *
	 * @param string $job_id Job identifier.
	 * @return array<string, mixed>|null Persisted job row or null.
	 * @since 1.7.1
	 */
	public function get_persisted_job( string $job_id ): ?array {
		return $this->repository->get_job( $job_id );
	}

	/**
	 * Return dashboard status and recent history for configurable jobs.
	 *
	 * @return array<string, mixed> Scheduler status payload.
	 * @since 1.7.0
	 */
	public function get_status(): array {
		$this->sync();

		$rows      = $this->repository->get_jobs_by_id( $this->registry->get_registered_ids() );
		$retention = $this->get_retention_days();
		$jobs      = array();
		foreach ( $this->registry->all() as $definition ) {
			if ( $definition->system_managed ) {
				continue;
			}

			$id     = $definition->get_id();
			$jobs[] = $this->format_job_status( $id, $definition, $rows[ $id ] ?? array(), $retention );
		}

		return array(
			'jobs'           => $jobs,
			'jobs_count'     => count( $jobs ),
			'retention_days' => $retention,
			'timezone'       => $this->get_site_timezone(),
		);
	}

	/**
	 * Claim the requested occurrence, run its handler and persist the outcome.
	 *
	 * @param JobDefinition             $definition    Job definition.
	 * @param string                    $job_id       Recurring or targeted job identifier.
	 * @param bool                      $force         Whether to bypass the due time for a manual run.
	 * @param string|null               $now           Optional MySQL datetime timestamp override.
	 * @param array<string, mixed>      $payload       Optional execution context payload data.
	 * @return ExecutionResult Outcome.
	 * @since 1.7.0
	 */
	private function execute_job(
		JobDefinition $definition,
		string $job_id,
		bool $force,
		?string $now,
		array $payload = array()
	): ExecutionResult {
		$run_id    = Str::random_id();
		$now_time  = $now ?? Date::now();
		$next_slot = null;
		if ( ! $definition->prevents_overlap() && $job_id === $definition->get_id() ) {
			$next_slot = fn ( array $row ): string => $this->calculate_next_run( (int) $row['schedule_interval'], $row['preferred_run_time'], $now_time );
		}
		$current_attempt = $this->repository->start_run( $job_id, $run_id, $definition->get_lease_seconds(), $force, $now_time, $next_slot );
		if ( 0 === $current_attempt ) {
			$reason = sprintf( 'Job [%s] is unavailable, paused, already running, or not yet due.', $job_id );
			$this->log( $reason );
			return ExecutionResult::skipped( $reason );
		}

		if ( empty( $payload ) && str_contains( $job_id, ':' ) ) {
			$parts              = explode( ':', $job_id );
			$target_val         = $parts[1] ?? '';
			$payload['link_id'] = $target_val;
			$payload['target']  = $target_val;
		}

		$context = new ExecutionContext( $job_id, $run_id, $current_attempt, $force, $now_time, $payload );

		$this->log( sprintf( 'Executing job [%s] (Attempt %d, Run ID: %s)...', $job_id, $current_attempt, $run_id ) );

		$start_ts = microtime( true );

		try {
			$result = $definition->run( $context );
		} catch ( \Throwable $exception ) {
			$result = ExecutionResult::failure( $exception->getMessage() );
		}

		$duration_ms = (int) round( ( microtime( true ) - $start_ts ) * 1000 );

		$finished_at = $now ?? Date::now();
		$next_run    = fn ( array $row ): string => $this->calculate_next_run(
			(int) $row['schedule_interval'],
			$row['preferred_run_time'],
			$finished_at
		);

		if ( $result->is_success() ) {
			$this->repository->record_success( $job_id, $run_id, $run_id, $now_time, $next_run, $duration_ms, $result->get_summary(), $finished_at );
		} elseif ( $result->is_skipped() ) {
			$this->repository->record_skipped( $job_id, $run_id, $run_id, $now_time, $next_run, $duration_ms, $result->get_summary(), $finished_at );
		} else {
			$policy = $definition->get_retry_policy();
			$retry  = ! $result->is_fatal() && $policy->is_retryable( $current_attempt );
			if ( $retry ) {
				$retry_at = $policy->calculate_next_retry( $current_attempt, (int) strtotime( $finished_at . ' UTC' ) );
				$next_run = gmdate( 'Y-m-d H:i:s', $retry_at );
			}
			$retry_scheduled = $this->repository->record_failure( $job_id, $run_id, $run_id, $now_time, $next_run, ! $retry, $duration_ms, (string) $result->get_error(), $finished_at );
			if ( $retry_scheduled ) {
				$result = ExecutionResult::retrying( (string) $result->get_error() );
			}
		}
		$this->log( sprintf( 'Job [%s] %s in %dms. %s', $job_id, $result->get_status(), $duration_ms, $result->get_error() ?? $result->get_summary() ) );

		return $result;
	}

	/**
	 * Log a message to the registered logger or error_log.
	 *
	 * @param string $message Message to log.
	 * @return void
	 * @since 1.7.0
	 */
	private function log( string $message ): void {
		if ( is_callable( $this->logger ) ) {
			call_user_func( $this->logger, $message );
		}
	}

	/**
	 * Get the internal JobRegistry.
	 *
	 * @return JobRegistry
	 * @since 1.7.0
	 */
	public function get_registry(): JobRegistry {
		return $this->registry;
	}

	/**
	 * Get the internal persistence repository.
	 *
	 * @return SchedulerRepository
	 * @since 1.7.0
	 */
	public function get_repository(): SchedulerRepository {
		return $this->repository;
	}

	/**
	 * Get the configured execution history retention period in days.
	 *
	 * @return int Number of days (0 indicates indefinite retention / disabled pruning).
	 * @since 1.7.0
	 */
	public function get_retention_days(): int {
		if ( null !== $this->settings_api ) {
			$stored_retention = $this->settings_api->get_option( Constants::SETTING_CRON_HISTORY_RETENTION_DAYS );
			if ( null !== $stored_retention && '' !== trim( (string) $stored_retention ) && is_numeric( $stored_retention ) && (int) $stored_retention >= 0 ) {
				return (int) $stored_retention;
			}
			return Constants::DEFAULT_CRON_HISTORY_RETENTION_DAYS;
		}

		return $this->retention_days;
	}

	/**
	 * Update the execution history retention period in days.
	 *
	 * @param int $retention_days Number of days (0 disables automatic pruning).
	 * @return void
	 * @throws \InvalidArgumentException When retention days is negative.
	 * @since 1.7.0
	 */
	public function set_retention_days( int $retention_days ): void {
		if ( $retention_days < 0 ) {
			throw new \InvalidArgumentException( 'Retention days must be a non-negative integer.' );
		}

		$this->retention_days = $retention_days;

		if ( null !== $this->settings_api ) {
			$this->settings_api->update_option(
				Constants::SETTING_CRON_HISTORY_RETENTION_DAYS,
				(string) $retention_days,
				Date::now(),
				false
			);
		}
	}

	/**
	 * Prune old terminal execution runs according to the retention policy.
	 *
	 * @param int|null $retention_days Optional override for retention days.
	 * @return int Total number of deleted history rows.
	 * @since 1.7.0
	 */
	public function prune_history( ?int $retention_days = null ): int {
		$days = ( null !== $retention_days ) ? max( 0, $retention_days ) : $this->get_retention_days();

		$pruned = $this->repository->prune_history( $days );
		if ( $pruned > 0 ) {
			$this->log( sprintf( 'Pruned %d stale cron execution history rows according to retention policies.', $pruned ) );
		}

		return $pruned;
	}

	/**
	 * Clear terminal execution run history across all jobs or for a specific job.
	 *
	 * @param string|null $job_id Optional job identifier to scope deletion.
	 * @return int Total number of deleted history rows.
	 * @since 1.7.0
	 */
	public function clear_history( ?string $job_id = null ): int {
		return $this->repository->clear_history( $job_id );
	}

	/**
	 * Get the authoritative configured site timezone.
	 *
	 * @return string Timezone identifier (e.g. 'UTC' or 'Europe/London').
	 * @since 1.7.0
	 */
	public function get_site_timezone(): string {
		if ( null !== $this->settings_api ) {
			$stored_tz = $this->settings_api->get_option( 'site_timezone' );
			if ( null === $stored_tz || '' === trim( (string) $stored_tz ) ) {
				$stored_tz = $this->settings_api->get_option( 'timezone' );
			}
			$tz = trim( (string) $stored_tz );
			if ( '' !== $tz && in_array( $tz, \DateTimeZone::listIdentifiers(), true ) ) {
				return $tz;
			}
		}

		return Constants::DEFAULT_TIMEZONE;
	}

	/**
	 * Calculate the next execution datetime based on recurrence interval,
	 * optional preferred time of day (HH:MM), and reference time.
	 *
	 * When a preferred time of day is configured on daily or weekly schedules,
	 * the next occurrence is calculated in the configured site timezone and
	 * converted to UTC for MySQL storage.
	 *
	 * @param int         $interval_seconds Recurring interval in seconds.
	 * @param string|null $preferred_run_time   Optional time of day in 'HH:MM' format.
	 * @param string|null $from_time        Optional reference datetime string.
	 * @return string MySQL UTC datetime string ('Y-m-d H:i:s').
	 * @since 1.7.0
	 */
	public function calculate_next_run(
		int $interval_seconds,
		?string $preferred_run_time = null,
		?string $from_time = null
	): string {
		$clean_pref = ( null !== $preferred_run_time && '' !== trim( $preferred_run_time ) ) ? trim( $preferred_run_time ) : null;

		if ( null !== $clean_pref && preg_match( '/^([01][0-9]|2[0-3]):[0-5][0-9]$/', $clean_pref ) && $interval_seconds >= 86400 && 0 === $interval_seconds % 86400 ) {
			try {
				$site_tz   = new \DateTimeZone( $this->get_site_timezone() );
				$utc_tz    = new \DateTimeZone( 'UTC' );
				$ref_utc   = new \DateTimeImmutable( $from_time ?? 'now', $utc_tz );
				$ref_local = $ref_utc->setTimezone( $site_tz );

				list( $hours, $minutes ) = explode( ':', $clean_pref );
				$candidate               = $ref_local->setTime( (int) $hours, (int) $minutes, 0 );

				if ( $candidate <= $ref_local ) {
					$days      = intdiv( $interval_seconds, 86400 );
					$candidate = $candidate->modify( "+{$days} days" );
				}

				return $candidate->setTimezone( $utc_tz )->format( 'Y-m-d H:i:s' );
			} catch ( \Throwable $exception ) {
				// Fall back to standard epoch calculation if timezone parsing fails.
			}
		}

		$base_epoch = null !== $from_time ? (int) strtotime( $from_time . ' UTC' ) : time();
		return gmdate( 'Y-m-d H:i:s', $base_epoch + max( 1, $interval_seconds ) );
	}

	/**
	 * Resolve the effective history retention in days for a job (or targeted job instance).
	 *
	 * Persisted cron_jobs configuration takes precedence; falls back to global retention when NULL.
	 * Returns 0 for indefinite retention.
	 *
	 * @param string $job_id Job identifier (supports targeted IDs like base_id:target).
	 * @return int Effective retention in days (0 for indefinite).
	 * @since 1.7.0
	 */
	public function get_effective_job_retention( string $job_id ): int {
		$base_id = str_contains( $job_id, ':' ) ? explode( ':', $job_id, 2 )[0] : trim( $job_id );
		$row     = $this->repository->get_job( $base_id );

		if ( ! empty( $row ) && array_key_exists( 'retention_days', $row ) && null !== $row['retention_days'] ) {
			$val = $row['retention_days'];
			if ( is_numeric( $val ) && (int) $val >= 0 ) {
				return (int) $val;
			}
		}

		return $this->get_retention_days();
	}

	/**
	 * Return the status dictionary for a single job by ID.
	 *
	 * @param string $job_id Unique job identifier.
	 * @return array<string, mixed> Job status payload.
	 *
	 * @throws \InvalidArgumentException When the job is unknown.
	 * @since 1.7.0
	 */
	public function get_single_job_status( string $job_id ): array {
		$definition = $this->registry->get( $job_id );
		if ( null === $definition ) {
			throw new \InvalidArgumentException(
				sprintf( 'Unknown background job identifier: %s', $job_id )
			);
		}

		$row = $this->repository->get_job( $job_id ) ?? array();
		return $this->format_job_status( $job_id, $definition, $row, $this->get_retention_days() );
	}

	/** Format a registered job and its five most recent runs for the dashboard. */
	private function format_job_status( string $job_id, JobDefinition $definition, array $job_row, int $retention_days ): array {
		$recent_runs = $this->repository->get_job_runs( $job_id, 5 );

		$persisted_interval  = isset( $job_row['schedule_interval'] )
			? (int) $job_row['schedule_interval']
			: $definition->get_interval_seconds();
		$persisted_pref_time = isset( $job_row['preferred_run_time'] ) && '' !== trim( (string) $job_row['preferred_run_time'] )
			? (string) $job_row['preferred_run_time']
			: null;
		$persisted_enabled   = ! empty( $job_row['is_enabled'] );

		$persisted_retention = ( isset( $job_row['retention_days'] ) && is_numeric( $job_row['retention_days'] ) && (int) $job_row['retention_days'] >= 0 )
			? (int) $job_row['retention_days']
			: null;

		$retention_is_customized  = ( null !== $persisted_retention );
		$effective_retention_days = null !== $persisted_retention ? $persisted_retention : $retention_days;

		$is_customized = ( $persisted_interval !== $definition->get_interval_seconds() )
			|| ( null !== $persisted_pref_time )
			|| ( $persisted_enabled !== $definition->is_enabled() )
			|| $retention_is_customized;

		return array(
			'id'                           => $job_id,
			'title'                        => $definition->get_title(),
			'interval_seconds'             => $persisted_interval,
			'recommended_interval_seconds' => $definition->get_interval_seconds(),
			'preferred_run_time'           => $persisted_pref_time,
			'is_customized'                => $is_customized,
			'status'                       => (string) ( $job_row['status'] ?? 'idle' ),
			'is_enabled'                   => $persisted_enabled,
			'retention_days'               => $persisted_retention,
			'retention_is_customized'      => $retention_is_customized,
			'effective_retention_days'     => $effective_retention_days,
			'next_run_at'                  => ! empty( $job_row['next_run_at'] ) ? Date::to_iso( (string) $job_row['next_run_at'] ) : null,
			'last_run_at'                  => ! empty( $job_row['last_run_at'] ) ? Date::to_iso( (string) $job_row['last_run_at'] ) : null,
			'last_finished_at'             => ! empty( $job_row['last_finished_at'] ) ? Date::to_iso( (string) $job_row['last_finished_at'] ) : null,
			'attempts'                     => (int) ( $job_row['attempts'] ?? 0 ),
			'max_attempts'                 => (int) ( $job_row['max_attempts'] ?? $definition->get_retry_policy()->get_max_attempts() ),
			'last_error'                   => $job_row['last_error'] ?? null,
			'recent_runs'                  => array_map(
				function ( array $run_record ): array {
					return array(
						'id'             => (string) ( $run_record['id'] ?? '' ),
						'status'         => (string) ( $run_record['status'] ?? '' ),
						'attempt'        => (int) ( $run_record['attempt'] ?? 1 ),
						'started_at'     => Date::to_iso( (string) ( $run_record['started_at'] ?? '' ) ),
						'finished_at'    => ! empty( $run_record['finished_at'] ) ? Date::to_iso( (string) $run_record['finished_at'] ) : null,
						'duration_ms'    => isset( $run_record['duration_ms'] ) ? (int) $run_record['duration_ms'] : null,
						'output_summary' => $run_record['output_summary'] ?? null,
						'error_message'  => $run_record['error_message'] ?? null,
					);
				},
				$recent_runs
			),
		);
	}

	/**
	 * Update schedule settings for a registered background job.
	 *
	 * @param string               $job_id Unique job identifier.
	 * @param array<string, mixed> $params Update parameters (interval_seconds, preferred_run_time, is_enabled).
	 * @return array<string, mixed> Updated job details.
	 *
	 * @throws \InvalidArgumentException When the job ID is unknown or parameters are invalid.
	 * @since 1.7.0
	 */
	public function update_job( string $job_id, array $params ): array {
		$clean_id   = trim( $job_id );
		$definition = $this->registry->get( $clean_id );

		if ( null === $definition || $clean_id !== $definition->get_id() ) {
			throw new \InvalidArgumentException(
				sprintf( 'Unknown background job identifier: %s', $clean_id )
			);
		}
		$this->require_configurable_job( $definition );

		$interval = null;
		if ( isset( $params['interval_seconds'] ) ) {
			$interval = (int) $params['interval_seconds'];
			if ( $interval < 300 ) {
				throw new \InvalidArgumentException(
					'Recurrence interval must be at least 300 seconds (5 minutes).'
				);
			}
		}

		$this->repository->sync_registered_jobs( array( $definition ) );
		$this->repository->edit_schedule(
			$clean_id,
			fn ( array $row ) => $this->update_locked_schedule( $clean_id, $row, $params, $interval ?? (int) $row['schedule_interval'] )
		);
		return $this->get_single_job_status( $clean_id );
	}

	/** Apply only the requested preferences to the latest persisted schedule. */
	private function update_locked_schedule( string $clean_id, array $current_row, array $params, int $interval ): void {
		$preferred_run_time = null;
		if ( array_key_exists( 'preferred_run_time', $params ) ) {
			if ( null !== $params['preferred_run_time'] && '' !== trim( (string) $params['preferred_run_time'] ) ) {
				$time_str = trim( (string) $params['preferred_run_time'] );
				if ( ! preg_match( '/^([01][0-9]|2[0-3]):[0-5][0-9]$/', $time_str ) ) {
					throw new \InvalidArgumentException(
						'Preferred time must be in 24-hour format (HH:MM).'
					);
				}
				$preferred_run_time = $time_str;
			}
		} else {
			$preferred_run_time = isset( $current_row['preferred_run_time'] ) && '' !== trim( (string) $current_row['preferred_run_time'] )
				? (string) $current_row['preferred_run_time']
				: null;
		}

		$is_enabled = null;
		if ( array_key_exists( 'is_enabled', $params ) && null !== $params['is_enabled'] ) {
			$is_enabled = (bool) $params['is_enabled'];
		}

		$update_retention = false;
		$retention_days   = null;
		if ( array_key_exists( 'retention_days', $params ) ) {
			$raw_retention = $params['retention_days'];
			if ( null !== $raw_retention ) {
				if ( ! is_numeric( $raw_retention ) || (int) $raw_retention < 0 || (float) (int) $raw_retention !== (float) $raw_retention ) {
					throw new \InvalidArgumentException(
						'Retention days must be null or a non-negative integer.'
					);
				}
				$retention_days = (int) $raw_retention;
			}
			$update_retention = true;
		}

		// Calculate next_run_at if the job is not currently active/running.
		$next_run_at      = null;
		$is_running       = 'running' === ( $current_row['status'] ?? '' );
		$schedule_changed = $interval !== (int) $current_row['schedule_interval']
			|| ( $current_row['preferred_run_time'] ?? null ) !== $preferred_run_time
			|| ( true === $is_enabled && empty( $current_row['is_enabled'] ) );
		if ( ! $is_running && $schedule_changed ) {
			$next_run_at = $this->calculate_next_run( $interval, $preferred_run_time, Date::now() );
		}

		$this->repository->update_job_schedule(
			$clean_id,
			$interval,
			$preferred_run_time,
			$is_enabled,
			$next_run_at,
			$update_retention,
			$retention_days
		);
	}

	/**
	 * Reset a background job to its recommended default schedule.
	 *
	 * @param string $job_id Unique job identifier.
	 * @return array<string, mixed> Reset job details.
	 *
	 * @throws \InvalidArgumentException When the job ID is unknown.
	 * @since 1.7.0
	 */
	public function reset_job( string $job_id ): array {
		$clean_id   = trim( $job_id );
		$definition = $this->registry->get( $clean_id );

		if ( null === $definition || $clean_id !== $definition->get_id() ) {
			throw new \InvalidArgumentException(
				sprintf( 'Unknown background job identifier: %s', $clean_id )
			);
		}
		$this->require_configurable_job( $definition );

		$this->repository->sync_registered_jobs( array( $definition ) );
		$this->repository->edit_schedule(
			$clean_id,
			function ( array $row ) use ( $clean_id, $definition ): void {
				$interval = $definition->get_interval_seconds();
				$next_run = 'running' === $row['status'] ? null : $this->calculate_next_run( $interval );
				$this->repository->reset_job_schedule( $clean_id, $interval, $definition->is_enabled(), $next_run );
			}
		);
		return $this->get_single_job_status( $clean_id );
	}

	/**
	 * Reject manual execution and schedule changes for system jobs.
	 *
	 * @param JobDefinition $definition Registered job.
	 * @throws \InvalidArgumentException If the job is system managed.
	 */
	private function require_configurable_job( JobDefinition $definition ): void {
		if ( $definition->system_managed ) {
			throw new \InvalidArgumentException( __( 'This background job is managed by PeakURL.', 'peakurl' ) );
		}
	}
}
