<?php
/**
 * Database repository for scheduler jobs and execution history.
 *
 * @package PeakURL\Database
 * @since 1.7.0
 */

declare(strict_types=1);

namespace PeakURL\Database;

use PeakURL\Core\Scheduler\JobDefinition;
use PeakURL\Services\Database\PeakURL_DB;
use PeakURL\Utils\Date;
use PeakURL\Utils\Str;

// If this file is called directly, abort.
if ( ! defined( 'ABSPATH' ) ) {
	exit( 'Direct access forbidden.' );
}

/**
 * SchedulerRepository — database persistence for cron jobs and execution runs.
 *
 * Encapsulates all SQL queries for due discovery, atomic process-safe claiming,
 * execution history, and state transitions.
 *
 * @since 1.7.0
 */
class SchedulerRepository {

	/**
	 * Database wrapper instance.
	 *
	 * @var PeakURL_DB
	 * @since 1.7.0
	 */
	private PeakURL_DB $db;

	/** Shared by automatic retention and manual history clearing. */
	private const string FINISHED_HISTORY = "cr.status != 'running' AND (
		cr.status != 'retrying' OR (cr.finished_at IS NOT NULL AND
			(queue.attempts = 0 OR queue.status NOT IN ('idle', 'running')))
	)";

	/**
	 * Create a new scheduler repository.
	 *
	 * @param PeakURL_DB $db Database wrapper instance.
	 * @since 1.7.0
	 */
	public function __construct( PeakURL_DB $db ) {
		$this->db = $db;
	}

	/**
	 * Synchronize declared JobDefinitions with the database table.
	 *
	 * Inserts missing jobs and refreshes titles and retry policies. Dashboard
	 * overrides and worker state survive synchronization.
	 *
	 * @param array<string, JobDefinition> $definitions Registered definitions.
	 * @return void
	 * @since 1.7.0
	 */
	public function sync_registered_jobs( array $definitions ): void {
		$now  = Date::now();
		$ids  = array_map( static fn ( JobDefinition $job ): string => $job->get_id(), $definitions );
		$rows = $this->get_jobs_by_id( array_values( $ids ) );

		foreach ( $definitions as $def ) {
			$retry = $def->get_retry_policy();
			$row   = $rows[ $def->get_id() ] ?? null;
			if ( $def->system_managed && null !== $row && (
				! $row['is_enabled'] || (int) $row['schedule_interval'] !== $def->get_interval_seconds()
				|| null !== $row['preferred_run_time'] || null !== $row['retention_days']
			) ) {
				$this->reset_job_schedule( $def->get_id(), $def->get_interval_seconds(), true, 'running' === $row['status'] ? null : $now );
			}
			if ( null !== $row && $row['title'] === $def->get_title()
				&& (int) $row['max_attempts'] === $retry->get_max_attempts()
				&& (int) $row['retry_delay'] === $retry->get_initial_delay() ) {
				continue;
			}
			$this->db->upsert(
				'cron_jobs',
				array(
					'id'                => $def->get_id(),
					'title'             => $def->get_title(),
					'schedule_interval' => $def->get_interval_seconds(),
					'next_run_at'       => $now,
					'max_attempts'      => $retry->get_max_attempts(),
					'retry_delay'       => $retry->get_initial_delay(),
					'is_enabled'        => $def->is_enabled() ? 1 : 0,
					'created_at'        => $now,
					'updated_at'        => $now,
				),
				array( 'title', 'max_attempts', 'retry_delay' )
			);
		}
	}

	/**
	 * Enqueue or update a targeted one-off or scheduled background job.
	 *
	 * Idempotently creates or re-enables the job record without duplicating rows.
	 *
	 * @param string      $job_id           Unique job identifier.
	 * @param string      $title            Human-readable job title.
	 * @param int         $interval_seconds Recurring interval (0 for one-off).
	 * @param string|null $run_at           Target execution timestamp (UTC).
	 * @param int         $max_attempts     Max retry attempts.
	 * @param int         $retry_delay      Initial retry delay in seconds.
	 * @return string The effective enqueued job identifier.
	 * @since 1.7.1
	 */
	public function enqueue_job(
		string $job_id,
		string $title,
		int $interval_seconds = 0,
		?string $run_at = null,
		int $max_attempts = 3,
		int $retry_delay = 60
	): string {
		$now     = Date::now();
		$primary = str_ends_with( $job_id, ':next' ) ? substr( $job_id, 0, -5 ) : $job_id;
		$next    = $primary . ':next';
		$fields  = array(
			'id'                => $primary,
			'title'             => $title,
			'schedule_interval' => $interval_seconds,
			'next_run_at'       => $run_at ?? $now,
			'max_attempts'      => $max_attempts,
			'retry_delay'       => $retry_delay,
			'created_at'        => $now,
			'updated_at'        => $now,
		);
		return $this->transaction(
			function () use ( $primary, $next, $fields ): string {
				// Inserting first also serializes two producers creating the same new target.
				$this->db->upsert( 'cron_jobs', $fields, array( 'id' ) );
				$rows = $this->lock_job_slots( $primary, $next );

				$primary_running = 'running' === $rows[ $primary ]['status'];
				$next_row        = $rows[ $next ] ?? array();
				$next_running    = 'running' === ( $next_row['status'] ?? '' );
				$target          = $primary_running || $next_running || ! empty( $next_row['is_enabled'] ) ? $next : $primary;

				$fields['id']       = $target;
				$fields['attempts'] = 0;
				$updates            = array( 'title', 'next_run_at', 'attempts', 'updated_at' );
				if ( ! $next_running ) {
					$fields['status']     = $primary_running ? 'waiting' : 'idle';
					$fields['is_enabled'] = $primary_running ? 0 : 1;
					$updates[]            = 'status';
					$updates[]            = 'is_enabled';
				}
				$this->db->upsert( 'cron_jobs', $fields, $updates );
				return $target;
			}
		);
	}

	/**
	 * Retrieve all due or stale-claimed background jobs.
	 *
	 * @param string|null $now Optional MySQL datetime timestamp for testing.
	 * @return array<int, array<string, mixed>> Due job rows.
	 * @since 1.7.0
	 */
	public function get_due_jobs( ?string $now = null ): array {
		$now_time = $now ?? Date::now();

		$sql = 'SELECT * FROM cron_jobs
			WHERE is_enabled = 1
			AND status != :waiting_status
			AND (
				( status != :running_status AND next_run_at <= :now_time_due )
				OR
				( status = :running_status_lock AND lock_expires_at IS NOT NULL AND lock_expires_at <= :now_time_stale )
			)
			ORDER BY next_run_at ASC';

		$results = $this->db->get_results(
			$sql,
			array(
				'waiting_status'      => 'waiting',
				'running_status'      => 'running',
				'now_time_due'        => $now_time,
				'running_status_lock' => 'running',
				'now_time_stale'      => $now_time,
			)
		);

		return is_array( $results ) ? $results : array();
	}

	/**
	 * Atomically claim a job for exclusive execution.
	 *
	 * Ensures that between separate concurrent PHP processes, exactly one
	 * process acquires the lock. Also allows recovering stale locks whose
	 * lease expired.
	 *
	 * @param string      $job_id        Job identifier.
	 * @param string      $lock_token    Unique token generated for this attempt.
	 * @param int         $lease_seconds Lock lease duration in seconds.
	 * @param bool        $force         True to bypass due timestamp (for manual execution).
	 * @param string|null $now           Optional MySQL datetime timestamp for testing.
	 * @return bool True if the claim was acquired, false if claimed by another process.
	 * @since 1.7.0
	 */
	public function claim_job(
		string $job_id,
		string $lock_token,
		int $lease_seconds = 300,
		bool $force = false,
		?string $now = null
	): bool {
		return $this->transaction(
			fn () => $this->claim_locked_job( $job_id, $lock_token, $lease_seconds, $force, $now ?? Date::now(), null ) > 0
		);
	}

	/**
	 * Reserve an occurrence and insert its history in the same transaction.
	 * For overlapping recurring jobs the next occurrence may start on schedule.
	 * The run ID also identifies the owner of the current schedule.
	 */
	public function start_run( string $job_id, string $run_id, int $lease_seconds, bool $force, string $now, ?callable $next_occurrence ): int {
		return $this->transaction(
			function () use ( $job_id, $run_id, $lease_seconds, $force, $now, $next_occurrence ): int {
				$attempt = $this->claim_locked_job( $job_id, $run_id, $lease_seconds, $force, $now, $next_occurrence );
				if ( $attempt > 0 ) {
					$this->record_run_start( $job_id, $attempt, $now, $run_id );
				}
				return $attempt;
			}
		);
	}

	/** Lock both queue slots in a consistent order before deciding who can run. */
	private function claim_locked_job( string $job_id, string $token, int $lease_seconds, bool $force, string $now, ?callable $next_occurrence ): int {
		$is_next = str_ends_with( $job_id, ':next' );
		$primary = $is_next ? substr( $job_id, 0, -5 ) : $job_id;
		$next    = $primary . ':next';
		$rows    = $this->lock_job_slots( $primary, $next );
		$row     = $rows[ $job_id ] ?? null;
		$sibling = $rows[ $is_next ? $primary : $next ] ?? null;
		if ( empty( $row['is_enabled'] ) || 'waiting' === $row['status'] ) {
			return 0;
		}
		if ( 'running' === ( $sibling['status'] ?? '' ) && ( null === $sibling['lock_expires_at'] || $sibling['lock_expires_at'] > $now ) ) {
			return 0;
		}

		$overlap_next_run = null !== $next_occurrence ? $next_occurrence( $row ) : null;
		$running          = 'running' === $row['status'];
		if ( $running ) {
			$lease_active = null === $row['lock_expires_at'] || $row['lock_expires_at'] > $now;
			if ( $lease_active && ! ( $force && null !== $overlap_next_run ) ) {
				return 0;
			}
			if ( null === $overlap_next_run ) {
				$this->db->update(
					'cron_runs',
					array(
						'status'        => 'failed',
						'finished_at'   => $now,
						'error_message' => 'Worker lease expired.',
					),
					array(
						'id'     => $row['lock_token'],
						'job_id' => $job_id,
						'status' => 'running',
					)
				);
			}
		} elseif ( ! $force && $row['next_run_at'] > $now ) {
			return 0;
		}

		if ( null !== $overlap_next_run ) {
			// Several history rows may be active, but each worker still has a bounded lease.
			$this->db->query(
				"UPDATE cron_runs SET status = 'failed', finished_at = :now, error_message = 'Worker lease expired.'
				WHERE job_id = :job_id AND status = 'running' AND started_at <= :cutoff",
				array(
					'now'    => $now,
					'job_id' => $job_id,
					'cutoff' => gmdate( 'Y-m-d H:i:s', strtotime( $now . ' UTC' ) - max( 30, $lease_seconds ) ),
				)
			);
		}

		$attempt = 'failed' === $row['status'] || ( $running && null !== $overlap_next_run ) ? 1 : (int) $row['attempts'] + 1;
		$fields  = array(
			'status'          => 'running',
			'attempts'        => $attempt,
			'locked_at'       => $now,
			'lock_token'      => $token,
			'lock_expires_at' => $overlap_next_run ?? gmdate( 'Y-m-d H:i:s', strtotime( $now . ' UTC' ) + max( 30, $lease_seconds ) ),
			'updated_at'      => $now,
		);
		if ( null !== $overlap_next_run ) {
			$fields['next_run_at'] = $overlap_next_run;
		}
		$this->db->update( 'cron_jobs', $fields, array( 'id' => $job_id ) );
		return $attempt;
	}

	/** Read primary and follow-up queue slots under lock. */
	private function lock_job_slots( string $primary, string $next ): array {
		return array_column(
			$this->db->get_results(
				'SELECT * FROM cron_jobs WHERE id IN (:primary_id, :next_id) ORDER BY id FOR UPDATE',
				array(
					'primary_id' => $primary,
					'next_id'    => $next,
				)
			),
			null,
			'id'
		);
	}

	/** Join the caller's transaction, or commit this queue transition atomically. */
	private function transaction( callable $operation ): mixed {
		if ( $this->db->in_transaction() ) {
			return $operation();
		}
		$this->db->begin_transaction();
		try {
			$result = $operation();
			$this->db->commit();
			return $result;
		} catch ( \Throwable $exception ) {
			$this->db->roll_back();
			throw $exception;
		}
	}

	/**
	 * Insert a running record into cron_runs.
	 *
	 * @param string      $job_id     Job identifier.
	 * @param int         $attempt    Attempt number.
	 * @param string|null $started_at Start timestamp.
	 * @param string|null $run_id Optional ID shared with the worker claim.
	 * @return string Run ID.
	 * @since 1.7.0
	 */
	public function record_run_start( string $job_id, int $attempt, ?string $started_at = null, ?string $run_id = null ): string {
		$run_id   ??= Str::random_id();
		$start_time = $started_at ?? Date::now();

		$this->db->insert(
			'cron_runs',
			array(
				'id'         => $run_id,
				'job_id'     => $job_id,
				'status'     => 'running',
				'attempt'    => max( 1, $attempt ),
				'started_at' => $start_time,
				'created_at' => $start_time,
			)
		);

		return $run_id;
	}

	/**
	 * Record a successful job execution, release the lock, and advance schedule.
	 *
	 * @param string      $job_id         Job identifier.
	 * @param string      $run_id         Run execution identifier.
	 * @param string      $lock_token     Lock token held by the current runner.
	 * @param string      $started_at     Timestamp when execution began.
	 * @param string|callable $next_run_at Next timestamp or a calculation using the locked schedule.
	 * @param int         $duration_ms    Duration in milliseconds.
	 * @param string|null $output_summary Summary message.
	 * @param string|null $now            Current timestamp override.
	 * @return void
	 * @since 1.7.0
	 */
	public function record_success(
		string $job_id,
		string $run_id,
		string $lock_token,
		string $started_at,
		string|callable $next_run_at,
		int $duration_ms,
		?string $output_summary = null,
		?string $now = null
	): void {
		$this->finish_run( $job_id, $run_id, $lock_token, $started_at, $next_run_at, $duration_ms, 'success', $output_summary, null, $now ?? Date::now() );
	}

	/**
	 * Record a skipped job execution, release the lock, and advance schedule.
	 *
	 * @param string      $job_id         Job identifier.
	 * @param string      $run_id         Run execution identifier.
	 * @param string      $lock_token     Lock token held by current runner.
	 * @param string      $started_at     Timestamp when execution began.
	 * @param string|callable $next_run_at Next timestamp or a calculation using the locked schedule.
	 * @param int         $duration_ms    Duration in milliseconds.
	 * @param string|null $output_summary Summary or skip reason.
	 * @param string|null $now            Current timestamp override.
	 * @return void
	 * @since 1.7.0
	 */
	public function record_skipped(
		string $job_id,
		string $run_id,
		string $lock_token,
		string $started_at,
		string|callable $next_run_at,
		int $duration_ms,
		?string $output_summary = null,
		?string $now = null
	): void {
		$this->finish_run( $job_id, $run_id, $lock_token, $started_at, $next_run_at, $duration_ms, 'skipped', $output_summary, null, $now ?? Date::now() );
	}

	/**
	 * Record a failed execution, handle retry or terminal status, and release lock.
	 *
	 * @param string      $job_id        Job identifier.
	 * @param string      $run_id        Run execution identifier.
	 * @param string      $lock_token    Lock token held by current runner.
	 * @param string      $started_at    Timestamp when execution started.
	 * @param string|callable $next_run_at Timestamp or calculation for the next occurrence.
	 * @param bool        $is_terminal   True if max attempts reached or fatal error.
	 * @param int         $duration_ms   Duration in milliseconds.
	 * @param string      $error_message Sanitized error message.
	 * @param string|null $now           Current timestamp override.
	 * @return bool Whether this run scheduled a retry.
	 * @since 1.7.0
	 */
	public function record_failure(
		string $job_id,
		string $run_id,
		string $lock_token,
		string $started_at,
		string|callable $next_run_at,
		bool $is_terminal,
		int $duration_ms,
		string $error_message,
		?string $now = null
	): bool {
		return $this->finish_run( $job_id, $run_id, $lock_token, $started_at, $next_run_at, $duration_ms, $is_terminal ? 'failed' : 'retrying', null, $error_message, $now ?? Date::now() );
	}

	/**
	 * Finish history and advance the owning schedule together. Evaluate the next
	 * occurrence under the row lock so edits and re-enqueues survive completion.
	 */
	private function finish_run( string $job_id, string $run_id, string $token, string $started_at, string|callable $next_run_at, int $duration_ms, string $status, ?string $summary, ?string $error, string $now ): bool {
		return $this->transaction(
			function () use ( $job_id, $run_id, $token, $started_at, $next_run_at, $duration_ms, $status, $summary, $error, $now ): bool {
				$row = $this->db->get_row( 'SELECT * FROM cron_jobs WHERE id = :id FOR UPDATE', array( 'id' => $job_id ) );

				$owns_schedule = ( $row['lock_token'] ?? null ) === $token;
				$one_off       = isset( $row['schedule_interval'] ) && 0 === (int) $row['schedule_interval'];
				$requeued      = $one_off && 0 === (int) $row['attempts'];
				if ( 'retrying' === $status && ( ! $owns_schedule || empty( $row['is_enabled'] ) || $requeued ) ) {
					$status = 'failed';
				}
				$error = null !== $error ? mb_strcut( $error, 0, 65535, 'UTF-8' ) : null;
				if ( null !== $summary ) {
					$summary = trim( $summary );
					if ( 'skipped' === $status && ! str_starts_with( $summary, 'Skipped: ' ) ) {
						$summary = 'Skipped: ' . $summary;
					}
					$summary = mb_substr( $summary, 0, 255, 'UTF-8' );
				}
				$this->db->update(
					'cron_runs',
					array(
						'status'         => $status,
						'finished_at'    => $now,
						'duration_ms'    => max( 0, $duration_ms ),
						'output_summary' => $summary,
						'error_message'  => $error,
					),
					array(
						'id'     => $run_id,
						'job_id' => $job_id,
						'status' => 'running',
					)
				);
				if ( ! $owns_schedule ) {
					return false;
				}

				$terminal   = $one_off && ! $requeued && 'retrying' !== $status;
				$job_status = $terminal || ( 'failed' === $status && ! $requeued ) ? $status : 'idle';
				$next_run   = $requeued ? $row['next_run_at'] : ( is_string( $next_run_at ) ? $next_run_at : $next_run_at( $row ) );

				$this->db->update(
					'cron_jobs',
					array(
						'status'           => $job_status,
						'locked_at'        => null,
						'lock_token'       => null,
						'lock_expires_at'  => null,
						'attempts'         => $requeued || null === $error ? 0 : $row['attempts'],
						'last_run_at'      => $started_at,
						'last_finished_at' => $now,
						'last_error'       => $error,
						'next_run_at'      => $next_run,
						'is_enabled'       => $one_off ? (int) ! $terminal : $row['is_enabled'],
						'updated_at'       => $now,
					),
					array( 'id' => $job_id )
				);
				if ( $one_off ) {
					$this->promote_next_job_if_waiting( $job_id, $now );
				}
				return 'retrying' === $status;
			}
		);
	}

	/**
	 * Promote a waiting :next follow-up job to runnable after primary finishes.
	 *
	 * @param string $job_id   Completed job identifier.
	 * @param string $now_time Current UTC timestamp.
	 * @return void
	 * @since 1.7.1
	 */
	private function promote_next_job_if_waiting( string $job_id, string $now_time ): void {
		if ( str_ends_with( $job_id, ':next' ) ) {
			return;
		}

		$next_id = $job_id . ':next';

		$this->db->query(
			'UPDATE cron_jobs
			SET status = :idle_status,
				is_enabled = 1,
				attempts = 0,
				next_run_at = IF(next_run_at > :now_time, next_run_at, :now_time2),
				updated_at = :now_time3
			WHERE id = :next_id
			AND status = :waiting_status',
			array(
				'idle_status'    => 'idle',
				'now_time'       => $now_time,
				'now_time2'      => $now_time,
				'now_time3'      => $now_time,
				'next_id'        => $next_id,
				'waiting_status' => 'waiting',
			)
		);
	}

	/**
	 * Retrieve a single job row by ID.
	 *
	 * @param string $job_id Job identifier.
	 * @return array<string, mixed>|null Job row or null.
	 * @since 1.7.0
	 */
	public function get_job( string $job_id ): ?array {
		$row = $this->db->get_row_by( 'cron_jobs', array( 'id' => $job_id ) );

		return is_array( $row ) ? $row : null;
	}

	/**
	 * Retrieve the registered schedules displayed by the dashboard.
	 *
	 * @param string[] $ids Registered job IDs.
	 * @return array<string, array<string, mixed>> Rows indexed by job ID.
	 */
	public function get_jobs_by_id( array $ids ): array {
		return array_column( $this->db->get_results_where_in( 'cron_jobs', 'id', $ids ), null, 'id' );
	}

	/**
	 * Retrieve recent run history for a specific job.
	 *
	 * @param string $job_id Job identifier.
	 * @param int    $limit  Maximum number of history items to return.
	 * @return array<int, array<string, mixed>> Execution run rows.
	 * @since 1.7.0
	 */
	public function get_job_runs( string $job_id, int $limit = 20 ): array {
		$results = $this->db->get_results(
			'SELECT * FROM cron_runs
			WHERE job_id = :job_id
			ORDER BY created_at DESC
			LIMIT ' . max( 1, (int) $limit ),
			array(
				'job_id' => $job_id,
			)
		);

		return is_array( $results ) ? $results : array();
	}

	/**
	 * Retrieve recent run history across all jobs.
	 *
	 * @param int $limit Maximum number of history items to return.
	 * @return array<int, array<string, mixed>> Execution run rows.
	 * @since 1.7.0
	 */
	public function get_latest_runs( int $limit = 50 ): array {
		$results = $this->db->get_results(
			'SELECT * FROM cron_runs
			ORDER BY created_at DESC
			LIMIT ' . max( 1, (int) $limit )
		);

		return is_array( $results ) ? $results : array();
	}

	/**
	 * Prune old terminal execution history records according to per-job effective retention.
	 *
	 * Preserves active runs and attempts that are still awaiting a retry.
	 * Bounded batch deletion with safety limit iterations.
	 *
	 * @param int         $global_retention_days Fallback global retention in days (0 disables automatic pruning for inherited jobs).
	 * @param int         $batch_size            Maximum number of records to delete per batch.
	 * @param string|null $now                   Optional UTC timestamp override for testing.
	 * @return int Total number of pruned history rows.
	 * @since 1.7.0
	 */
	public function prune_history( int $global_retention_days, int $batch_size = 500, ?string $now = null ): int {
		$global_days = max( 0, $global_retention_days );
		$now_time    = $now ?? Date::now();
		$cutoff      = gmdate( 'Y-m-d H:i:s', strtotime( $now_time . ' UTC' ) - ( $global_days * 86400 ) );
		$limit       = max( 1, min( 5000, (int) $batch_size ) );

		$total_deleted  = 0;
		$max_iterations = 10;
		$iterations     = 0;

		$sql = 'DELETE FROM cron_runs
		WHERE id IN (
			SELECT id FROM (
				SELECT cr.id
				FROM cron_runs AS cr
				INNER JOIN cron_jobs AS cj ON cj.id = SUBSTRING_INDEX(cr.job_id, \':\', 1)
				INNER JOIN cron_jobs AS queue ON queue.id = cr.job_id
				WHERE ' . self::FINISHED_HISTORY . '
				AND (
					(cj.retention_days IS NOT NULL AND cj.retention_days > 0 AND cr.created_at < DATE_SUB(:now_time, INTERVAL cj.retention_days DAY))
					OR
					(cj.retention_days IS NULL AND :global_retention > 0 AND cr.created_at < :global_cutoff)
				)
				LIMIT ' . $limit . '
			) AS batch_to_prune
		)';

		do {
			$deleted = $this->db->query(
				$sql,
				array(
					'now_time'         => $now_time,
					'global_retention' => $global_days,
					'global_cutoff'    => $cutoff,
				)
			);

			$total_deleted += $deleted;
			++$iterations;
		} while ( $deleted === $limit && $iterations < $max_iterations );

		return $total_deleted;
	}

	/**
	 * Clear finished execution run history across all jobs or for a specific job.
	 *
	 * Active runs and attempts awaiting a retry are protected.
	 *
	 * @param string|null $job_id Optional job identifier to scope deletion.
	 * @return int Total number of deleted history rows.
	 * @since 1.7.0
	 */
	public function clear_history( ?string $job_id = null ): int {
		$sql = 'DELETE cr FROM cron_runs AS cr
			INNER JOIN cron_jobs AS queue ON queue.id = cr.job_id
			WHERE ' . self::FINISHED_HISTORY;
		if ( null !== $job_id && '' !== trim( $job_id ) ) {
			return $this->db->query( $sql . ' AND cr.job_id = :job_id', array( 'job_id' => trim( $job_id ) ) );
		}
		return $this->db->query( $sql );
	}

	/** Serialize a dashboard edit with worker claims, completions and other edits. */
	public function edit_schedule( string $job_id, callable $edit ): void {
		$this->transaction(
			function () use ( $job_id, $edit ): void {
				$row = $this->db->get_row( 'SELECT * FROM cron_jobs WHERE id = :id FOR UPDATE', array( 'id' => $job_id ) );
				if ( null === $row ) {
					throw new \InvalidArgumentException( sprintf( 'Background job row not found: %s', $job_id ) );
				}
				$edit( $row );
			}
		);
	}

	/**
	 * Update schedule configuration for a registered background job.
	 *
	 * @param string      $job_id           Unique job identifier.
	 * @param int         $interval_seconds Cadence in seconds.
	 * @param string|null $preferred_run_time   Optional preferred time of day (HH:MM) or null.
	 * @param bool|null   $is_enabled       Optional enabled state or null to preserve.
	 * @param string|null $next_run_at      Optional recalculated next run timestamp.
	 * @param bool        $update_retention Whether retention_days should be updated.
	 * @param int|null    $retention_days   Retention override in days, 0 for indefinite, or null to inherit.
	 * @return bool True if updated successfully.
	 * @since 1.7.0
	 */
	public function update_job_schedule(
		string $job_id,
		int $interval_seconds,
		?string $preferred_run_time = null,
		?bool $is_enabled = null,
		?string $next_run_at = null,
		bool $update_retention = false,
		?int $retention_days = null
	): bool {
		$fields = array(
			'schedule_interval'  => max( 1, $interval_seconds ),
			'preferred_run_time' => ( null !== $preferred_run_time && '' !== trim( $preferred_run_time ) ) ? trim( $preferred_run_time ) : null,
			'updated_at'         => Date::now(),
		);

		if ( null !== $is_enabled ) {
			$fields['is_enabled'] = $is_enabled ? 1 : 0;
		}

		if ( null !== $next_run_at ) {
			$fields['next_run_at'] = $next_run_at;
		}

		if ( $update_retention ) {
			$fields['retention_days'] = ( null !== $retention_days ) ? max( 0, $retention_days ) : null;
		}

		return (bool) $this->db->update(
			'cron_jobs',
			$fields,
			array( 'id' => $job_id )
		);
	}

	/**
	 * Reset a background job to its recommended default schedule.
	 *
	 * Restores default recurrence interval and enabled state, and resets retention
	 * to NULL (inheriting global retention default).
	 *
	 * @param string      $job_id           Unique job identifier.
	 * @param int         $default_interval Built-in recommended interval in seconds.
	 * @param bool        $default_enabled  Built-in recommended enabled state.
	 * @param string|null $next_run_at      Recalculated next run timestamp.
	 * @return bool True if reset successfully.
	 * @since 1.7.0
	 */
	public function reset_job_schedule(
		string $job_id,
		int $default_interval,
		bool $default_enabled,
		?string $next_run_at = null
	): bool {
		$fields = array(
			'schedule_interval'  => max( 1, $default_interval ),
			'preferred_run_time' => null,
			'retention_days'     => null,
			'is_enabled'         => $default_enabled ? 1 : 0,
			'updated_at'         => Date::now(),
		);

		if ( null !== $next_run_at ) {
			$fields['next_run_at'] = $next_run_at;
		}

		return (bool) $this->db->update(
			'cron_jobs',
			$fields,
			array( 'id' => $job_id )
		);
	}
}
