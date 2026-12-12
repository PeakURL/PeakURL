<?php
/**
 * Link persistence and data access queries.
 *
 * @package PeakURL\Features\Links
 * @since 1.0.0
 */

declare(strict_types=1);

namespace PeakURL\Features\Links;

use PeakURL\Api\LinksApi;
use PeakURL\Core\Auth\Authorization;
use PeakURL\Core\Errors\ApiException;
use PeakURL\Services\Database\PeakURL_DB;
use PeakURL\Services\Database\Query;
use PeakURL\Services\Database\Sql;
use PeakURL\Utils\Date;

// If this file is called directly, abort.
if ( ! defined( 'ABSPATH' ) ) {
	exit( 'Direct access forbidden.' );
}

/**
 * Repository — Link database operations, query builders, and row lookups.
 *
 * @since 1.0.0
 */
class Repository {

	/**
	 * Database wrapper instance.
	 *
	 * @var PeakURL_DB
	 * @since 1.0.0
	 */
	private PeakURL_DB $db;

	/**
	 * Low-level links query API.
	 *
	 * @var LinksApi
	 * @since 1.0.0
	 */
	private LinksApi $links_api;

	/**
	 * Authorization service.
	 *
	 * @var Authorization
	 * @since 1.0.0
	 */
	private Authorization $authorization;

	/**
	 * Create a new Link Data query handler.
	 *
	 * @param PeakURL_DB         $db            Database wrapper.
	 * @param LinksApi           $links_api     Low-level links query helper.
	 * @param Authorization|null $authorization Optional authorization helper.
	 * @since 1.0.0
	 */
	public function __construct(
		PeakURL_DB $db,
		LinksApi $links_api,
		?Authorization $authorization = null
	) {
		$this->db            = $db;
		$this->links_api     = $links_api;
		$this->authorization = $authorization ?? new Authorization();
	}

	/**
	 * Get the database wrapper instance.
	 *
	 * @return PeakURL_DB
	 * @since 1.0.0
	 */
	public function get_db(): PeakURL_DB {
		return $this->db;
	}

	/**
	 * Get the low-level links query API instance.
	 *
	 * @return LinksApi
	 * @since 1.0.0
	 */
	public function get_links_api(): LinksApi {
		return $this->links_api;
	}

	/**
	 * Find a URL row by primary ID, short code, or alias with click aggregates.
	 *
	 * @param string $id URL ID, short code, or alias.
	 * @return array<string, mixed>|null Formatted database row or null.
	 * @since 1.0.0
	 */
	public function find_url_row( string $id ): ?array {
		return $this->links_api->get_link_by_identifier( $id );
	}

	/**
	 * Find raw link row by primary ID directly without joining click stats.
	 *
	 * @param string $id Link ID.
	 * @return array<string, mixed>|null Link row or null.
	 * @since 1.0.0
	 */
	public function get_link_by_id( string $id ): ?array {
		return $this->db->get_row_by(
			'urls',
			array( 'id' => $id ),
		);
	}

	/**
	 * Find a public-facing URL row by short code or alias without status/expiry filtering.
	 *
	 * @param string $code Short code or alias.
	 * @return array<string, mixed>|null URL row or null.
	 * @since 1.0.0
	 */
	public function find_link_access_row( string $code ): ?array {
		return $this->links_api->get_link_access_row( $code );
	}

	/**
	 * Find a public-facing URL row by short code or alias with active status and expiry check.
	 *
	 * @param string $code Short code or alias.
	 * @return array<string, mixed>|null URL row or null.
	 * @since 1.0.0
	 */
	public function find_public_url_row( string $code ): ?array {
		return $this->links_api->get_public_link_by_code( $code, \PeakURL\Utils\Date::now() );
	}

	/**
	 * Determine whether a short code or alias is already stored in the links table.
	 *
	 * @param string $code Short code or alias to check.
	 * @return bool True if already taken.
	 * @since 1.0.0
	 */
	public function short_code_exists( string $code ): bool {
		return $this->links_api->short_code_exists( $code );
	}

	/**
	 * Validate that the current user has permission to view links.
	 *
	 * @param array<string, mixed> $user Current user row.
	 * @return void
	 *
	 * @throws ApiException When the user cannot view links.
	 * @since 1.0.0
	 */
	public function validate_link_access( array $user ): void {
		if ( $this->authorization->has_capability( $user, 'view_links' ) ) {
			return;
		}

		throw new ApiException(
			__( 'You do not have permission to view links.', 'peakurl' ),
			403,
		);
	}

	/**
	 * Get the role of a user by primary ID.
	 *
	 * @param string $user_id User primary ID.
	 * @return string|null User role string or null.
	 * @since 1.7.0
	 */
	public function get_user_role( string $user_id ): ?string {
		return $this->db->get_var(
			'SELECT role FROM users WHERE id = :id LIMIT 1',
			array( 'id' => $user_id ),
		);
	}

	/**
	 * Return the query details for a link collection.
	 *
	 * @param array<string, mixed> $user            Current authenticated user row.
	 * @param array<string, mixed> $query           Query parameters.
	 * @param callable|null        $filter_callback Optional callback to apply user filter.
	 * @param callable             $period_resolver Callback to resolve analytics bounds.
	 * @return array<string, mixed> Link collection query details.
	 * @since 1.0.0
	 */
	public function get_link_collection_query(
		array $user,
		array $query,
		?callable $filter_callback,
		callable $period_resolver
	): array {
		$search         = trim( (string) ( $query['search'] ?? '' ) );
		$requested_sort = (string) ( $query['sortBy'] ?? 'createdAt' );
		if ( in_array( strtolower( $requested_sort ), array( 'clicks', 'uniqueclicks' ), true ) ) {
			if ( ! $this->authorization->is_admin( $user ) ) {
				throw new ApiException(
					__( 'You do not have permission to sort by analytics metrics.', 'peakurl' ),
					403
				);
			}
		}

		$sort_by      = Query::sort_column(
			$this->get_link_sort_columns(),
			$requested_sort,
			'u.created_at',
		);
		$sort_order   = Query::sort_direction(
			$query['sortOrder'] ?? 'desc',
		);
		$conditions   = array();
		$params       = array();
		$stats_params = $this->get_link_stats_period_params( $query, $period_resolver );

		if ( '' !== $search ) {
			$conditions[]                 = '(
	                u.title LIKE :search_title ESCAPE \'\\\\\'
	                OR LOWER(u.alias) LIKE :search_alias ESCAPE \'\\\\\'
	                OR LOWER(u.short_code) LIKE :search_short_code ESCAPE \'\\\\\'
	                OR u.destination_url LIKE :search_destination ESCAPE \'\\\\\'
	            )';
			$search_like                  = '%' . $this->db->esc_like( $search ) . '%';
			$search_code_like             = '%' .
				strtolower( $this->db->esc_like( $search ) ) .
				'%';
			$params['search_title']       = $search_like;
			$params['search_alias']       = $search_code_like;
			$params['search_short_code']  = $search_code_like;
			$params['search_destination'] = $search_like;
		}

		$status = trim( (string) ( $query['status'] ?? '' ) );

		if ( 'trashed' === $status ) {
			$conditions[]            = 'u.status = :status_filter';
			$params['status_filter'] = 'trashed';
		} elseif ( 'active' === $status ) {
			$conditions[]            = '(u.status = :status_filter AND (u.expires_at IS NULL OR u.expires_at > :now_active))';
			$params['status_filter'] = 'active';
			$params['now_active']    = Date::now();
		} elseif ( 'inactive' === $status ) {
			$conditions[]            = 'u.status = :status_filter';
			$params['status_filter'] = 'inactive';
		} elseif ( 'expired' === $status ) {
			$conditions[]                        = '(u.status = :status_filter_expired OR (u.status != :status_filter_not_trashed AND u.expires_at IS NOT NULL AND u.expires_at <= :now_expired))';
			$params['status_filter_expired']     = 'expired';
			$params['status_filter_not_trashed'] = 'trashed';
			$params['now_expired']               = Date::now();
		} elseif ( 'all' === $status || '' === $status ) {
			$conditions[]                    = 'u.status != :status_filter_exclude';
			$params['status_filter_exclude'] = 'trashed';
		}

		if ( null !== $filter_callback ) {
			$filter_callback( $user, $conditions, $params, 'u' );
		} else {
			$this->validate_link_access( $user );
		}

		return array(
			'where'       => ! empty( $conditions )
				? 'WHERE ' . implode( ' AND ', $conditions )
				: '',
			'params'      => $params,
			'statsParams' => $stats_params,
			'sortBy'      => $sort_by,
			'sortOrder'   => $sort_order,
		);
	}

	/**
	 * Resolve optional click-stat query period bounds for a link collection.
	 *
	 * @param array<string, mixed> $query           Raw query parameters.
	 * @param callable             $period_resolver Callback to resolve date period bounds.
	 * @return array<string, string> Bound parameters for click stats.
	 * @since 1.2.1
	 */
	public function get_link_stats_period_params(
		array $query,
		callable $period_resolver
	): array {
		$range = trim( (string) ( $query['range'] ?? '' ) );

		if ( '' === $range ) {
			return array();
		}

		$period = $period_resolver(
			$range,
			(string) ( $query['from'] ?? '' ),
			(string) ( $query['to'] ?? '' ),
		);
		$params = array();

		if ( null !== ( $period['start_at'] ?? null ) ) {
			$params['stats_start_at'] = (string) $period['start_at'];
		}

		if ( null !== ( $period['end_at'] ?? null ) ) {
			$params['stats_end_at'] = (string) $period['end_at'];
		}

		return $params;
	}

	/**
	 * Return the allowed link sort keys mapped to SQL columns.
	 *
	 * @return array<string, string> API sort keys mapped to SQL columns.
	 * @since 1.0.0
	 */
	public function get_link_sort_columns(): array {
		return array(
			'createdAt'    => 'u.created_at',
			'updatedAt'    => 'u.updated_at',
			'title'        => 'u.title',
			'clicks'       => 'click_count',
			'uniqueClicks' => 'unique_click_count',
			'status'       => 'u.status',
			'shortCode'    => 'u.short_code',
			'alias'        => 'u.alias',
			'health'       => 'link_health.status',
		);
	}

	/**
	 * Count matching link rows for a link collection query.
	 *
	 * @param string               $where  Prepared WHERE clause.
	 * @param array<string, mixed> $params Bound parameters.
	 * @return int Total matching rows.
	 * @since 1.0.0
	 */
	public function count_link_rows( string $where, array $params ): int {
		return $this->links_api->count_links_for_listing( $where, $params );
	}

	/**
	 * Retrieve link rows with click statistics for a link collection or export.
	 *
	 * @param string                $where        Prepared WHERE clause.
	 * @param array<string, mixed>  $params       Bound parameters.
	 * @param string                $sort_by      Safe sort column.
	 * @param string                $sort_order   Safe sort direction.
	 * @param int|null              $limit        Optional limit.
	 * @param int|null              $offset       Optional offset.
	 * @param array<string, string> $stats_params Bound click-stat period parameters.
	 * @return array<int, array<string, mixed>> Link rows.
	 * @since 1.0.0
	 */
	public function get_link_rows(
		string $where,
		array $params,
		string $sort_by,
		string $sort_order,
		?int $limit = null,
		?int $offset = null,
		array $stats_params = array()
	): array {
		return $this->links_api->query_link_rows(
			$where,
			$params,
			$sort_by,
			$sort_order,
			$limit,
			$offset,
			$stats_params,
		);
	}

	/**
	 * Calculate total click aggregates for a link collection query.
	 *
	 * @param string                    $where          Prepared WHERE clause.
	 * @param array<string, mixed>      $params         Query parameters.
	 * @param array<string, string>     $stats_params   Bound click-stat parameters.
	 * @param string|null               $click_where    Optional specific WHERE clause for click aggregation.
	 * @param array<string, mixed>|null $click_params   Optional query parameters for click aggregation.
	 * @param bool                      $include_clicks Whether to compute click metrics.
	 * @return array<string, int|null> Click aggregates.
	 * @since 1.5.2
	 */
	public function get_link_collection_stats(
		string $where,
		array $params,
		array $stats_params,
		?string $click_where = null,
		?array $click_params = null,
		bool $include_clicks = true
	): array {
		return $this->links_api->aggregate_link_stats(
			$where,
			$params,
			$stats_params,
			$click_where,
			$click_params,
			$include_clicks,
		);
	}

	/**
	 * Calculate total clicks for a link collection within a date window.
	 *
	 * @param string                $where             Prepared WHERE clause.
	 * @param array<string, mixed>  $params            Query parameters.
	 * @param array<string, string> $last_stats_params Period boundaries.
	 * @return array<string, int> Click counts.
	 * @since 1.5.2
	 */
	public function get_link_click_totals(
		string $where,
		array $params,
		array $last_stats_params
	): array {
		return $this->links_api->aggregate_link_clicks(
			$where,
			$params,
			$last_stats_params,
		);
	}

	/**
	 * Count trashed links for the current user.
	 *
	 * @param array<string, mixed> $user            Current user row.
	 * @param callable|null        $filter_callback Optional user filter callback.
	 * @return int Number of trashed links.
	 * @since 1.6.0
	 */
	public function count_trashed_links(
		array $user,
		?callable $filter_callback = null
	): int {
		$conditions = array( "u.status = 'trashed'" );
		$params     = array();

		if ( null !== $filter_callback ) {
			$filter_callback( $user, $conditions, $params, 'u' );
		} else {
			$this->validate_link_access( $user );
			if ( ! $this->authorization->is_admin( $user ) ) {
				$conditions[]                    = 'u.user_id = :trashed_count_user_id';
				$params['trashed_count_user_id'] = (string) ( $user['id'] ?? '' );
			}
		}

		return (int) $this->db->get_var(
			'SELECT COUNT(*) FROM urls u WHERE ' . implode( ' AND ', $conditions ),
			$params,
		);
	}

	/**
	 * Count expired links for the current user/scope.
	 *
	 * @param array<string, mixed> $user            Current user row.
	 * @param callable|null        $filter_callback Optional custom scope filter.
	 * @return int Number of expired links.
	 * @since 1.7.2
	 */
	public function count_expired_links(
		array $user,
		?callable $filter_callback = null
	): int {
		$conditions = array(
			"(u.status = 'expired' OR (u.status != 'trashed' AND u.expires_at IS NOT NULL AND u.expires_at <= :now_expired))",
		);
		$params     = array(
			'now_expired' => Date::now(),
		);

		if ( null !== $filter_callback ) {
			$filter_callback( $user, $conditions, $params, 'u' );
		} else {
			$this->validate_link_access( $user );
			if ( ! $this->authorization->is_admin( $user ) ) {
				$conditions[]                    = 'u.user_id = :expired_count_user_id';
				$params['expired_count_user_id'] = (string) ( $user['id'] ?? '' );
			}
		}

		return (int) $this->db->get_var(
			'SELECT COUNT(*) FROM urls u WHERE ' . implode( ' AND ', $conditions ),
			$params,
		);
	}

	/**
	 * Insert a new short URL row.
	 *
	 * @param array<string, mixed> $data Row data to insert.
	 * @return void
	 * @since 1.0.0
	 */
	public function insert_url( array $data ): void {
		$this->db->insert( 'urls', $data );
	}

	/**
	 * Execute an update on an existing short URL row.
	 *
	 * @param string               $id      URL ID.
	 * @param array<int, string>   $updates SQL fragment updates.
	 * @param array<string, mixed> $params  Bound parameter map.
	 * @return void
	 * @since 1.0.0
	 */
	public function update_url_fields(
		string $id,
		array $updates,
		array $params,
		?string $previous_status = null
	): void {
		$params['id'] = $id;
		$where        = ' WHERE id = :id';
		if ( null !== $previous_status ) {
			$where                    .= ' AND status = :previous_status';
			$params['previous_status'] = $previous_status;
		}

		$affected = $this->db->query(
			'UPDATE urls SET ' . implode( ', ', $updates ) . $where,
			$params,
		);
		if ( null !== $previous_status && 0 === $affected ) {
			throw new ApiException( __( 'The link status changed. Refresh the link and try again.', 'peakurl' ), 409 );
		}
	}

	/**
	 * Soft delete a short URL by marking it as trashed.
	 *
	 * @param string $id         URL ID.
	 * @param string $updated_at Timestamp string.
	 * @return bool True if row was updated.
	 * @since 1.0.0
	 */
	public function trash_url( string $id, string $updated_at ): bool {
		return $this->db->query(
			'UPDATE ' . Sql::quote_identifier( $this->db->table_name( 'urls' ) ) .
			' SET `status` = :status, `updated_at` = :updated_at
			WHERE `id` = :id AND `status` != :trashed_status',
			array(
				'status'         => 'trashed',
				'updated_at'     => $updated_at,
				'id'             => $id,
				'trashed_status' => 'trashed',
			)
		) > 0;
	}

	/**
	 * Restore a trashed short URL by marking it as active.
	 *
	 * @param string $id         URL ID.
	 * @param string $updated_at Timestamp string.
	 * @return bool True if row was updated.
	 * @since 1.6.0
	 */
	public function restore_url( string $id, string $updated_at ): bool {
		return $this->db->update(
			'urls',
			array(
				'status'     => 'active',
				'updated_at' => $updated_at,
			),
			array(
				'id'     => $id,
				'status' => 'trashed',
			),
		) > 0;
	}

	/**
	 * Permanently delete a short URL row and related click data.
	 *
	 * @param string $id URL row ID.
	 * @return bool True if row was deleted.
	 * @since 1.0.0
	 */
	public function delete_url_permanently( string $id ): bool {
		$this->db->begin_transaction();

		try {
			$this->db->update(
				'audit_logs',
				array( 'link_id' => null ),
				array( 'link_id' => $id ),
			);

			$this->db->delete(
				'clicks',
				array( 'url_id' => $id ),
			);

			$deleted = $this->db->delete(
				'urls',
				array( 'id' => $id ),
			) > 0;

			$this->db->commit();

			return $deleted;
		} catch ( \Throwable $exception ) {
			if ( $this->db->in_transaction() ) {
				$this->db->roll_back();
			}

			throw $exception;
		}
	}

	/**
	 * Find a subset of IDs owned by the given user.
	 *
	 * @param array<int, string> $ids     Target URL IDs.
	 * @param string             $user_id User primary ID.
	 * @return array<int, string> Owned IDs.
	 * @since 1.0.0
	 */
	public function get_owned_link_ids( array $ids, string $user_id ): array {
		return array_map(
			'strval',
			$this->db->get_col_where_in(
				'urls',
				'id',
				'id',
				$ids,
				array( 'user_id' => $user_id ),
			),
		);
	}

	/**
	 * Retrieve multiple URL rows by their IDs.
	 *
	 * @param array<int, string> $ids List of URL IDs.
	 * @return array<int, array<string, mixed>> Matching URL rows.
	 * @since 1.0.0
	 */
	public function get_links_by_ids( array $ids ): array {
		return $this->db->get_results_where_in(
			'urls',
			'id',
			$ids,
		);
	}

	/**
	 * Permanently delete multiple URL rows and cascade audit/clicks.
	 *
	 * Selects and locks candidate rows with FOR UPDATE in the transaction
	 * before updating audit logs, deleting clicks, and removing the URLs.
	 * Verifies that the affected row count matches the selected ID count
	 * before committing.
	 *
	 * @param array<int, string> $ids List of URL IDs to delete.
	 * @return array<int, string> Confirmed deleted URL IDs.
	 * @throws \RuntimeException When deleted row count does not match locked ID count.
	 * @since 1.0.0
	 */
	public function delete_links_permanently( array $ids ): array {
		if ( empty( $ids ) ) {
			return array();
		}

		$this->db->begin_transaction();

		try {
			$placeholders = $this->db->in_placeholders( $ids, 'del_id' );

			$deleted_ids = array_map(
				'strval',
				$this->db->get_col(
					'SELECT id FROM urls WHERE id IN (' . $placeholders['sql'] . ') FOR UPDATE',
					$placeholders['params'],
				),
			);

			if ( empty( $deleted_ids ) ) {
				$this->db->commit();

				return array();
			}

			$this->db->update_where_in(
				'audit_logs',
				array( 'link_id' => null ),
				'link_id',
				$deleted_ids,
			);

			$this->db->delete_where_in(
				'clicks',
				'url_id',
				$deleted_ids,
			);

			$affected_count = $this->db->delete_where_in(
				'urls',
				'id',
				$deleted_ids,
			);

			if ( count( $deleted_ids ) !== $affected_count ) {
				throw new \RuntimeException( 'Permanent deletion row count mismatch.' );
			}

			$this->db->commit();

			return $deleted_ids;
		} catch ( \Throwable $exception ) {
			if ( $this->db->in_transaction() ) {
				$this->db->roll_back();
			}

			throw $exception;
		}
	}

	/**
	 * Retrieve all trashed links accessible to the current user.
	 *
	 * @param array<string, mixed> $user            Current user row.
	 * @param callable|null        $filter_callback Optional user filter callback.
	 * @return array<int, array<string, mixed>> Trashed URL rows.
	 * @since 1.6.0
	 */
	public function get_trashed_links(
		array $user,
		?callable $filter_callback = null
	): array {
		$conditions = array( "u.status = 'trashed'" );
		$params     = array();

		if ( null !== $filter_callback ) {
			$filter_callback( $user, $conditions, $params, 'u' );
		} else {
			$this->validate_link_access( $user );
		}

		return $this->db->get_results(
			'SELECT u.* FROM urls u WHERE ' . implode( ' AND ', $conditions ),
			$params,
		);
	}

	/**
	 * Retrieve all links accessible to the current user for clearing.
	 *
	 * @param array<string, mixed> $user            Current user row.
	 * @param callable|null        $filter_callback Optional user filter callback.
	 * @return array<int, array<string, mixed>> All URL rows.
	 * @since 1.5.3
	 */
	public function get_accessible_links(
		array $user,
		?callable $filter_callback = null
	): array {
		$conditions = array();
		$params     = array();

		if ( null !== $filter_callback ) {
			$filter_callback( $user, $conditions, $params, 'u' );
		} else {
			$this->validate_link_access( $user );
		}

		$where = ! empty( $conditions )
			? 'WHERE ' . implode( ' AND ', $conditions )
			: '';

		return $this->db->get_results(
			'SELECT u.* FROM urls u ' . $where,
			$params,
		);
	}

	/**
	 * Find and transition active links that have expired.
	 *
	 * @param int $batch_limit Maximum links to expire in one run.
	 * @return array<int, array<string, mixed>> List of expired link rows.
	 * @since 1.7.0
	 */
	public function expire_due_links( int $batch_limit = 100 ): array {
		$batch_limit = max( 1, min( 500, $batch_limit ) );
		$now         = Date::now();

		$due_links = $this->db->get_results(
			'SELECT * FROM urls
			WHERE status = :active_status
			AND expires_at IS NOT NULL
			AND expires_at <= :cutoff_time
			LIMIT ' . $batch_limit,
			array(
				'active_status' => 'active',
				'cutoff_time'   => $now,
			)
		);

		if ( empty( $due_links ) || ! is_array( $due_links ) ) {
			return array();
		}

		$expired_links = array();
		foreach ( $due_links as $link ) {
			$id = (string) ( $link['id'] ?? '' );
			if ( '' === $id ) {
				continue;
			}

			$transitioned = $this->db->update(
				'urls',
				array(
					'status'     => 'expired',
					'updated_at' => $now,
				),
				array(
					'id'     => $id,
					'status' => 'active',
				),
			) > 0;

			if ( $transitioned ) {
				$link['status']     = 'expired';
				$link['updated_at'] = $now;
				$expired_links[]    = $link;
			}
		}

		return $expired_links;
	}

	/**
	 * Transition an active link that has expired to status 'expired'.
	 *
	 * @param string $id Link record ID.
	 * @return bool True if updated.
	 * @since 1.7.0
	 */
	public function expire_link( string $id ): bool {
		$now = Date::now();

		return $this->db->update(
			'urls',
			array(
				'status'     => 'expired',
				'updated_at' => $now,
			),
			array(
				'id'     => $id,
				'status' => 'active',
			)
		) > 0;
	}

	/**
	 * Retrieve stale trashed links for automatic retention purging.
	 *
	 * @param string $cutoff      Cutoff timestamp.
	 * @param int    $batch_limit Maximum rows to retrieve.
	 * @return array<int, array<string, mixed>> Stale trashed URL rows.
	 * @since 1.7.0
	 */
	public function get_stale_trashed_links( string $cutoff, int $batch_limit = 100 ): array {
		$batch_limit = max( 1, min( 500, $batch_limit ) );

		return $this->db->get_results(
			'SELECT * FROM urls
			WHERE status = :trashed_status
			AND updated_at <= :cutoff_time
			ORDER BY updated_at ASC
			LIMIT ' . $batch_limit,
			array(
				'trashed_status' => 'trashed',
				'cutoff_time'    => $cutoff,
			)
		);
	}

	/**
	 * Retrieve a single link health snapshot by link ID.
	 *
	 * @param string $link_id Link ID.
	 * @return array<string, mixed>|null Health row or null.
	 * @since 1.7.1
	 */
	public function get_link_health( string $link_id ): ?array {
		return $this->db->get_row_by(
			'link_health',
			array( 'link_id' => $link_id )
		);
	}

	/**
	 * Retrieve health records for multiple link IDs in a single batch query.
	 *
	 * @param array<int, string> $link_ids List of link IDs.
	 * @return array<string, array<string, mixed>> Health rows indexed by link_id.
	 * @since 1.7.1
	 */
	public function get_link_health_by_ids( array $link_ids ): array {
		$link_ids = Query::string_ids( $link_ids );
		if ( empty( $link_ids ) ) {
			return array();
		}

		$placeholders = $this->db->in_placeholders( $link_ids, 'link_health_id' );
		$rows         = $this->db->get_results(
			'SELECT * FROM link_health WHERE link_id IN (' . $placeholders['sql'] . ')',
			$placeholders['params']
		);

		if ( empty( $rows ) || ! is_array( $rows ) ) {
			return array();
		}

		$map = array();
		foreach ( $rows as $row ) {
			$id = (string) ( $row['link_id'] ?? '' );
			if ( '' !== $id ) {
				$map[ $id ] = $row;
			}
		}

		return $map;
	}

	/**
	 * Save or update link health inspection snapshot.
	 *
	 * @param string               $link_id Link ID.
	 * @param array<string, mixed> $data    Health snapshot data.
	 * @return bool True on success.
	 * @since 1.7.1
	 */
	public function save_link_health( string $link_id, array $data ): bool {
		$now             = Date::now();
		$data['link_id'] = $link_id;

		if ( empty( $data['created_at'] ) ) {
			$data['created_at'] = $now;
		}
		if ( empty( $data['updated_at'] ) ) {
			$data['updated_at'] = $now;
		}

		try {
			$affected = $this->db->upsert(
				'link_health',
				$data,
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

			return false !== $affected && is_int( $affected ) && $affected >= 0;
		} catch ( \Throwable $e ) {
			return false;
		}
	}

	/**
	 * Delete health inspection snapshot for a specific link.
	 *
	 * @param string $link_id Link ID.
	 * @return bool True on success.
	 * @since 1.7.1
	 */
	public function delete_link_health( string $link_id ): bool {
		try {
			$affected = $this->db->delete(
				'link_health',
				array( 'link_id' => $link_id )
			);

			return false !== $affected && is_int( $affected ) && $affected >= 0;
		} catch ( \Throwable $e ) {
			return false;
		}
	}
}
