<?php
/**
 * Model Context Protocol (MCP) server service.
 *
 * Implements JSON-RPC 2.0 protocol dispatching, capability negotiation,
 * authentication verification, tool listing, and tool execution.
 *
 * @package PeakURL\Features\Mcp
 * @since 1.8.0
 */

declare(strict_types=1);

namespace PeakURL\Features\Mcp;

use PeakURL\Core\Config\Constants as CoreConstants;
use PeakURL\Core\Errors\ApiException;
use PeakURL\Core\Security\Security;
use PeakURL\Features\Analytics\Service as AnalyticsService;
use PeakURL\Features\Links\Service as LinksService;
use PeakURL\Http\JsonResponse;
use PeakURL\Http\Request;
use PeakURL\Services\License\Registration;

// If this file is called directly, abort.
if ( ! defined( 'ABSPATH' ) ) {
	exit( 'Direct access forbidden.' );
}

/**
 * Service — MCP protocol engine and tool dispatcher.
 *
 * @since 1.8.0
 */
class Service {

	/**
	 * MCP authorization service.
	 *
	 * @var Authorization
	 * @since 1.8.0
	 */
	private readonly Authorization $authorization;

	/**
	 * Links domain service.
	 *
	 * @var LinksService
	 * @since 1.8.0
	 */
	private readonly LinksService $links;

	/**
	 * Analytics domain service.
	 *
	 * @var AnalyticsService
	 * @since 1.8.0
	 */
	private readonly AnalyticsService $analytics;

	/**
	 * Runtime configuration.
	 *
	 * @var array<string, mixed>
	 * @since 1.8.0
	 */
	private readonly array $config;

	/**
	 * Create an MCP service instance.
	 *
	 * @param Authorization    $authorization Authorization manager.
	 * @param LinksService     $links         Links domain service.
	 * @param AnalyticsService $analytics     Analytics domain service.
	 * @param array<string, mixed> $config    Runtime configuration.
	 * @param Registration      $registration Installation registration service.
	 * @since 1.8.0
	 */
	public function __construct(
		Authorization $authorization,
		LinksService $links,
		AnalyticsService $analytics,
		array $config,
		private Registration $registration
	) {
		$this->authorization = $authorization;
		$this->links         = $links;
		$this->analytics     = $analytics;
		$this->config        = $config;
	}

	/**
	 * Handle an incoming MCP HTTP request.
	 *
	 * @param Request $request Incoming HTTP request.
	 * @return array<string, mixed> Structured response array.
	 * @since 1.8.0
	 */
	public function handle_request( Request $request ): array {
		if ( ! $this->authorization->is_enabled() ) {
			return $this->error_response(
				null,
				Constants::MCP_UNAUTHORIZED,
				'MCP server is disabled on this instance.',
				503
			);
		}

		// Defend against DNS rebinding and cross-origin attacks.
		$host_error = $this->validate_origin_and_host( $request );
		if ( null !== $host_error ) {
			return $this->error_response(
				null,
				Constants::MCP_FORBIDDEN,
				$host_error,
				403
			);
		}

		// Negotiate and validate protocol version header if provided.
		$proto_header = $request->get_header( 'mcp-protocol-version' );
		if ( null !== $proto_header && trim( $proto_header ) !== Constants::PROTOCOL_VERSION ) {
			return $this->error_response( null, Constants::JSONRPC_INVALID_REQUEST, 'Unsupported MCP-Protocol-Version.', 400 );
		}

		// Validate Content-Type: Streamable HTTP requires application/json.
		$content_type = $request->get_header( 'Content-Type' );
		if ( 'application/json' !== strtolower( trim( explode( ';', (string) $content_type, 2 )[0] ) ) ) {
			return $this->error_response(
				null,
				Constants::JSONRPC_INVALID_REQUEST,
				'Unsupported Media Type: Content-Type must be application/json.',
				415
			);
		}

		// Validate Accept header if provided.
		$accept_header = $request->get_header( 'Accept' );
		if ( null !== $accept_header && ! self::accepts_json( $accept_header ) ) {
			return $this->error_response( null, Constants::JSONRPC_INVALID_REQUEST, 'Not Acceptable: Client must accept application/json.', 406 );
		}

		$raw_body = $request->get_raw_body();
		if ( '' === trim( $raw_body ) ) {
			$raw_body = (string) json_encode( $request->get_body_params() );
		}

		// Enforce maximum payload size (1MB).
		if ( strlen( $raw_body ) > 1048576 ) {
			return $this->error_response(
				null,
				Constants::JSONRPC_INVALID_REQUEST,
				'Payload Too Large: MCP request body exceeds 1MB limit.',
				413
			);
		}

		$payload = json_decode( (string) $raw_body, true );
		if ( JSON_ERROR_NONE !== json_last_error() ) {
			return $this->error_response(
				null,
				Constants::JSONRPC_PARSE_ERROR,
				'Invalid JSON: unable to parse request body.',
				400
			);
		}

		if ( ! is_array( $payload ) || array_is_list( $payload ) ) {
			return $this->error_response( null, Constants::JSONRPC_INVALID_REQUEST, 'Expected one JSON-RPC request object.', 400 );
		}

		$has_id  = array_key_exists( 'id', $payload );
		$id      = $has_id ? $payload['id'] : null;
		$jsonrpc = $payload['jsonrpc'] ?? '';
		$method  = $payload['method'] ?? '';

		if ( ( $has_id && ! is_string( $id ) && ! is_int( $id ) ) || '2.0' !== $jsonrpc || ! is_string( $method ) || '' === trim( $method ) ) {
			return $this->error_response(
				is_string( $id ) || is_int( $id ) ? $id : null,
				Constants::JSONRPC_INVALID_REQUEST,
				'Invalid Request: expected JSON-RPC 2.0 object with method string.',
				400
			);
		}

		$notification = str_starts_with( $method, 'notifications/' );
		$auth_context = null;
		try {
			if ( $notification || 'initialize' === $method || 'ping' === $method ) {
				$this->registration->require_registration();
			} else {
				$auth_context = $this->authorization->authenticate_request( $request );
			}
		} catch ( ApiException $e ) {
			return $this->error_response(
				$id,
				Constants::MCP_FORBIDDEN,
				$e->getMessage(),
				$e->get_status(),
				array(),
				$e->get_data()
			);
		}

		// Protocol negotiation requires registration but does not require a grant.
		if ( 'initialize' === $method ) {
			if ( ! $has_id ) {
				return $this->notification_response();
			}
			return $this->initialize( $id );
		}

		if ( $notification ) {
			return $this->notification_response();
		}

		if ( 'ping' === $method ) {
			if ( ! $has_id ) {
				return $this->notification_response();
			}
			return $this->success_response( $id, (object) array() );
		}

		if ( ! $auth_context ) {
			return $this->unauthorized_response( $id );
		}

		if ( 'tools/list' === $method ) {
			if ( ! $has_id ) {
				return $this->notification_response();
			}
			return $this->list_tools( $id, $auth_context );
		}

		if ( 'tools/call' === $method ) {
			if ( ! $has_id ) {
				return $this->notification_response();
			}
			return $this->call_tool( $id, (array) ( $payload['params'] ?? array() ), $auth_context, $request );
		}

		if ( ! $has_id ) {
			// Per JSON-RPC 2.0: Server MUST NOT reply to a Notification for an unrecognized method.
			return $this->notification_response();
		}

		return $this->error_response(
			$id,
			Constants::JSONRPC_METHOD_NOT_FOUND,
			sprintf( 'Method not found: %s', $method ),
			404
		);
	}

	/**
	 * Handle MCP initialize handshake.
	 *
	 * @param mixed                $id     JSON-RPC request ID.
	 * @return array<string, mixed> Response array.
	 * @since 1.8.0
	 */
	private function initialize( $id ): array {
		$result = array(
			'protocolVersion' => Constants::PROTOCOL_VERSION,
			'capabilities'    => array(
				'tools' => array(
					'listChanged' => false,
				),
			),
			'serverInfo'      => array(
				'name'    => Constants::SERVER_NAME,
				'version' => (string) ( $this->config[ CoreConstants::VERSION ] ?? CoreConstants::DEFAULT_VERSION ),
			),
		);

		return $this->success_response( $id, $result );
	}

	/**
	 * Handle tools/list request.
	 *
	 * @param mixed                $id           JSON-RPC request ID.
	 * @param array<string, mixed> $auth_context Authenticated context.
	 * @return array<string, mixed> Response array.
	 * @since 1.8.0
	 */
	private function list_tools( $id, array $auth_context ): array {
		$all_tools     = Registry::get_tools( $this->authorization->is_write_enabled() );
		$allowed_tools = array();

		foreach ( $all_tools as $tool_def ) {
			if ( null === $this->authorization->tool_denial_reason( $auth_context, $tool_def ) ) {
				$allowed_tools[] = array(
					'name'        => $tool_def['name'],
					'description' => $tool_def['description'],
					'inputSchema' => $tool_def['inputSchema'],
					'annotations' => array(
						'readOnlyHint'    => ! $tool_def['is_write'],
						'destructiveHint' => 'update_link' === $tool_def['name'],
						'openWorldHint'   => $tool_def['is_write'],
					),
				);
			}
		}

		return $this->success_response(
			$id,
			array(
				'tools' => $allowed_tools,
			)
		);
	}

	/**
	 * Handle tools/call request.
	 *
	 * @param mixed                $id           JSON-RPC request ID.
	 * @param array<string, mixed> $params       Tool call params.
	 * @param array<string, mixed> $auth_context Authenticated context.
	 * @param Request              $request      Original HTTP request.
	 * @return array<string, mixed> Response array.
	 * @since 1.8.0
	 */
	private function call_tool(
		$id,
		array $params,
		array $auth_context,
		Request $request
	): array {
		$tool_name = $params['name'] ?? '';
		$arguments = $params['arguments'] ?? array();
		if ( ! is_array( $arguments ) ) {
			return $this->error_response( $id, Constants::JSONRPC_INVALID_PARAMS, 'Expected an arguments object.', 400 );
		}

		if ( ! is_string( $tool_name ) || '' === $tool_name ) {
			return $this->error_response(
				$id,
				Constants::JSONRPC_INVALID_PARAMS,
				'Missing tool name in tools/call parameters.'
			);
		}

		$tool_def = Registry::get_tool( $tool_name );
		if ( ! $tool_def ) {
			return $this->error_response(
				$id,
				Constants::JSONRPC_METHOD_NOT_FOUND,
				sprintf( 'Unknown tool: %s', $tool_name )
			);
		}

		$denial = $this->authorization->tool_denial_reason( $auth_context, $tool_def );
		if ( null !== $denial ) {
			$headers = array();
			if ( 'insufficient_scope' === $denial ) {
				$headers['WWW-Authenticate'] = $this->bearer_challenge( $tool_def['scope'] ) . ', error="insufficient_scope"';
			}
			return $this->error_response(
				$id,
				Constants::MCP_FORBIDDEN,
				sprintf( 'Forbidden: Insufficient privileges or scope to execute tool "%s".', $tool_name ),
				403,
				$headers
			);
		}

		$validation_error = $this->validate_tool_arguments( $tool_def, $arguments );
		if ( null !== $validation_error ) {
			return $this->error_response(
				$id,
				Constants::JSONRPC_INVALID_PARAMS,
				$validation_error,
				400
			);
		}

		try {
			$tool_result = $this->execute_tool( $tool_name, $arguments, $auth_context, $request );

			return $this->success_response(
				$id,
				array(
					'content' => array(
						array(
							'type' => 'text',
							'text' => $tool_result['text'],
						),
					),
					'isError' => ! empty( $tool_result['is_error'] ),
				)
			);
		} catch ( \Throwable $e ) {
			if (
				$e instanceof \InvalidArgumentException ||
				$e instanceof \DomainException ||
				$e instanceof \PeakURL\Core\Errors\ApiException
			) {
				$message = $e->getMessage();
			} else {
				error_log( sprintf( 'PeakURL MCP tool [%s] internal error: %s', $tool_name, $e->getMessage() ) );
				$message = 'An internal server error occurred while executing the tool. Please check server logs.';
			}

			return $this->success_response(
				$id,
				array(
					'content' => array(
						array(
							'type' => 'text',
							'text' => sprintf( 'Tool execution failed: %s', $message ),
						),
					),
					'isError' => true,
				)
			);
		}
	}

	/**
	 * Execute a registered tool.
	 *
	 * @param string               $name         Tool name.
	 * @param array<string, mixed> $arguments    Tool arguments.
	 * @param array<string, mixed> $auth_context Authenticated context.
	 * @param Request              $request      Original HTTP request.
	 * @return array<string, mixed> Array with 'text' and optional 'is_error'.
	 * @since 1.8.0
	 */
	private function execute_tool(
		string $name,
		array $arguments,
		array $auth_context,
		Request $request
	): array {
		return match ( $name ) {
			'whoami'             => $this->tool_whoami( $auth_context ),
			'list_links'         => $this->tool_list_links( $arguments, $request ),
			'get_link'           => $this->tool_get_link( $arguments, $request ),
			'get_analytics'      => $this->tool_get_analytics( $arguments, $request ),
			'get_link_stats', 'get_link_locations' => $this->tool_link_analytics( $name, $arguments, $request ),
			'list_activity'      => $this->tool_list_activity( $arguments, $request ),
			'create_link'        => $this->tool_create_link( $arguments, $request ),
			'update_link'        => $this->tool_update_link( $arguments, $request ),
			default              => array(
				'text'     => sprintf( 'Unrecognized tool: %s', $name ),
				'is_error' => true,
			),
		};
	}

	/**
	 * Execute whoami tool.
	 *
	 * @param array<string, mixed> $auth_context Authenticated context.
	 * @return array<string, mixed>
	 * @since 1.8.0
	 */
	private function tool_whoami( array $auth_context ): array {
		$user       = $auth_context['user'];
		$connection = $auth_context['connection'];

		$data = array(
			'userId'        => (string) ( $user['id'] ?? '' ),
			'username'      => (string) ( $user['username'] ?? '' ),
			'displayName'   => (string) ( $user['display_name'] ?? ( $user['username'] ?? '' ) ),
			'role'          => (string) ( $user['role'] ?? 'editor' ),
			'siteUrl'       => (string) ( $this->config[ CoreConstants::SITE_URL ] ?? '' ),
			'grantedScopes' => $auth_context['scopes'] ?? array(),
			'client'        => $connection['client_name'] ?? ( $connection['client_id'] ?? 'MCP Client' ),
		);

		return array(
			'text' => (string) json_encode( $data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ),
		);
	}

	/**
	 * Execute list_links tool.
	 *
	 * @param array<string, mixed> $arguments Tool arguments.
	 * @param Request              $request   Original HTTP request.
	 * @return array<string, mixed>
	 * @since 1.8.0
	 */
	private function tool_list_links( array $arguments, Request $request ): array {
		$query = array(
			'search'    => (string) ( $arguments['search'] ?? '' ),
			'limit'     => $arguments['limit'] ?? 20,
			'page'      => $arguments['page'] ?? 1,
			'sortBy'    => (string) ( $arguments['sort'] ?? 'createdAt' ),
			'sortOrder' => (string) ( $arguments['order'] ?? 'desc' ),
		);

		$result = $this->links->list_urls( $request, $query );
		$urls   = $result['items'];

		$summary = array(
			'total' => $result['meta']['totalItems'],
			'count' => count( $urls ),
			'links' => array_map(
				static function ( array $url ): array {
					return array(
						'id'          => $url['id'],
						'shortCode'   => $url['shortCode'],
						'shortUrl'    => $url['shortUrl'],
						'title'       => $url['title'],
						'originalUrl' => $url['destinationUrl'],
						'clicks'      => $url['clicks'] ?? null,
						'status'      => $url['status'],
						'createdAt'   => $url['createdAt'],
					);
				},
				$urls
			),
		);

		return array(
			'text' => (string) json_encode( $summary, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ),
		);
	}

	/**
	 * Execute get_link tool.
	 *
	 * @param array<string, mixed> $arguments Tool arguments.
	 * @param Request              $request   Original HTTP request.
	 * @return array<string, mixed>
	 * @since 1.8.0
	 */
	private function tool_get_link( array $arguments, Request $request ): array {
		$id = trim( (string) ( $arguments['id'] ?? '' ) );
		if ( '' === $id ) {
			return array(
				'text'     => 'Link ID or alias is required.',
				'is_error' => true,
			);
		}

		$url = $this->links->find_url( $request, $id );
		if ( ! $url ) {
			return array(
				'text'     => sprintf( 'Link not found: %s', $id ),
				'is_error' => true,
			);
		}

		return array(
			'text' => (string) json_encode( $url, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ),
		);
	}

	/**
	 * Execute get_analytics tool.
	 *
	 * @param array<string, mixed> $arguments Tool arguments.
	 * @param Request              $request   Original HTTP request.
	 * @return array<string, mixed>
	 * @since 1.8.0
	 */
	private function tool_get_analytics( array $arguments, Request $request ): array {
		$days = min( 90, max( 1, (int) ( $arguments['days'] ?? 30 ) ) );

		$summary = $this->analytics->analytics_summary( $request, $days );

		return array(
			'text' => (string) json_encode( $summary, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ),
		);
	}

	/**
	 * Fetch per-link analytics for the requested number of local calendar days.
	 *
	 * @param string               $name      Registered analytics tool.
	 * @param array<string, mixed> $arguments Tool arguments.
	 * @param Request              $request   Original HTTP request.
	 * @return array<string, mixed>
	 */
	private function tool_link_analytics( string $name, array $arguments, Request $request ): array {
		$id     = $arguments['id'];
		$days   = $arguments['days'] ?? 30;
		$period = $this->analytics->get_analytics_period( $days );
		$from   = $period['start_date'];
		$to     = ( new \DateTimeImmutable( $from ) )->modify( '+' . ( $days - 1 ) . ' days' )->format( 'Y-m-d' );
		$result = 'get_link_stats' === $name
			? $this->analytics->link_stats( $request, $id, 'custom', $from, $to )
			: $this->analytics->link_location( $request, $id, 'custom', $from, $to );

		if ( null === $result ) {
			return array(
				'text'     => sprintf( 'Link not found: %s', $id ),
				'is_error' => true,
			);
		}

		return array( 'text' => (string) json_encode( $result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) );
	}

	/**
	 * Execute list_activity tool.
	 *
	 * @param array<string, mixed> $arguments Tool arguments.
	 * @param Request              $request   Original HTTP request.
	 * @return array<string, mixed>
	 * @since 1.8.0
	 */
	private function tool_list_activity( array $arguments, Request $request ): array {
		$limit = min( 50, max( 1, (int) ( $arguments['limit'] ?? 20 ) ) );

		$history = $this->analytics->activity_history(
			$request,
			array(
				'limit'    => $limit,
				'category' => 'links',
			)
		);

		return array(
			'text' => (string) json_encode( $history, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ),
		);
	}

	/**
	 * Execute create_link write tool.
	 *
	 * @param array<string, mixed> $arguments Tool arguments.
	 * @param Request              $request   Original HTTP request.
	 * @return array<string, mixed>
	 * @since 1.8.0
	 */
	private function tool_create_link( array $arguments, Request $request ): array {
		$url = trim( (string) ( $arguments['url'] ?? '' ) );
		if ( '' === $url ) {
			return array(
				'text'     => 'Valid destination URL is required.',
				'is_error' => true,
			);
		}

		$payload = array(
			'destinationUrl' => $url,
			'alias'          => ! empty( $arguments['alias'] ) ? trim( (string) $arguments['alias'] ) : null,
			'title'          => ! empty( $arguments['title'] ) ? trim( (string) $arguments['title'] ) : null,
			'utmSource'      => ! empty( $arguments['utm_source'] ) ? trim( (string) $arguments['utm_source'] ) : null,
			'utmMedium'      => ! empty( $arguments['utm_medium'] ) ? trim( (string) $arguments['utm_medium'] ) : null,
			'utmCampaign'    => ! empty( $arguments['utm_campaign'] ) ? trim( (string) $arguments['utm_campaign'] ) : null,
		);

		$created = $this->links->create_url( $request, array_filter( $payload, static fn( $v ) => null !== $v ) );

		return array(
			'text' => (string) json_encode( $created, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ),
		);
	}

	/**
	 * Execute update_link write tool.
	 *
	 * @param array<string, mixed> $arguments Tool arguments.
	 * @param Request              $request   Original HTTP request.
	 * @return array<string, mixed>
	 * @since 1.8.0
	 */
	private function tool_update_link( array $arguments, Request $request ): array {
		$id = trim( (string) ( $arguments['id'] ?? '' ) );
		if ( '' === $id ) {
			return array(
				'text'     => 'Link ID is required.',
				'is_error' => true,
			);
		}

		$payload = array();
		if ( isset( $arguments['url'] ) ) {
			$payload['destinationUrl'] = trim( (string) $arguments['url'] );
		}
		if ( isset( $arguments['title'] ) ) {
			$payload['title'] = trim( (string) $arguments['title'] );
		}
		if ( isset( $arguments['status'] ) ) {
			$payload['status'] = trim( (string) $arguments['status'] );
		}

		$updated = $this->links->update_url( $request, $id, $payload );
		if ( null === $updated ) {
			return array(
				'text'     => sprintf( 'Link not found: %s', $id ),
				'is_error' => true,
			);
		}

		return array(
			'text' => (string) json_encode( $updated, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ),
		);
	}

	/**
	 * Validate arguments against tool inputSchema.
	 *
	 * @param array<string, mixed> $tool_def  Tool definition from Registry.
	 * @param array<string, mixed> $arguments Caller arguments.
	 * @return string|null Error message or null if valid.
	 * @since 1.8.0
	 */
	public function validate_tool_arguments( array $tool_def, array $arguments ): ?string {
		$schema     = (array) ( $tool_def['inputSchema'] ?? array() );
		$required   = (array) ( $schema['required'] ?? array() );
		$properties = (array) ( $schema['properties'] ?? array() );

		// 1. Check additionalProperties: reject unknown arguments if false.
		if ( isset( $schema['additionalProperties'] ) && false === $schema['additionalProperties'] ) {
			foreach ( array_keys( $arguments ) as $arg_key ) {
				if ( ! array_key_exists( $arg_key, $properties ) ) {
					return sprintf( 'Unexpected argument: "%s" is not allowed.', $arg_key );
				}
			}
		}

		// 2. Verify required arguments.
		foreach ( $required as $req_field ) {
			if ( ! array_key_exists( $req_field, $arguments ) || null === $arguments[ $req_field ] || ( is_string( $arguments[ $req_field ] ) && '' === trim( $arguments[ $req_field ] ) ) ) {
				return sprintf( 'Missing required argument: %s', $req_field );
			}
		}

		// 3. Verify argument types, bounds, enums, and formats.
		foreach ( $arguments as $key => $val ) {
			if ( ! isset( $properties[ $key ] ) ) {
				continue;
			}

			$prop          = (array) $properties[ $key ];
			$expected_type = (string) ( $prop['type'] ?? 'string' );

			switch ( $expected_type ) {
				case 'integer':
					if ( ! is_int( $val ) ) {
						return sprintf( 'Argument "%s" must be an integer.', $key );
					}
					$int_val = (int) $val;
					if ( isset( $prop['minimum'] ) && $int_val < (int) $prop['minimum'] ) {
						return sprintf( 'Argument "%s" must be at least %d.', $key, (int) $prop['minimum'] );
					}
					if ( isset( $prop['maximum'] ) && $int_val > (int) $prop['maximum'] ) {
						return sprintf( 'Argument "%s" must be at most %d.', $key, (int) $prop['maximum'] );
					}
					break;

				case 'string':
				default:
					if ( ! is_string( $val ) ) {
						return sprintf( 'Argument "%s" must be a string.', $key );
					}
					$str_val = (string) $val;
					if ( isset( $prop['enum'] ) && is_array( $prop['enum'] ) ) {
						if ( ! in_array( $str_val, $prop['enum'], true ) ) {
							return sprintf(
								'Argument "%s" must be one of: %s.',
								$key,
								implode( ', ', $prop['enum'] )
							);
						}
					}
					if ( ( isset( $prop['format'] ) && 'uri' === $prop['format'] ) || 'url' === $key ) {
						$url_str = trim( $str_val );
						if ( ! filter_var( $url_str, FILTER_VALIDATE_URL ) || ( ! str_starts_with( $url_str, 'http://' ) && ! str_starts_with( $url_str, 'https://' ) ) ) {
							if ( 'url' === $key ) {
								return 'The destination URL must be a valid HTTP or HTTPS web address.';
							}
							return sprintf( 'Argument "%s" must be a valid HTTP or HTTPS URL.', $key );
						}
					}
					break;
			}
		}

		return null;
	}

	/**
	 * Validate Host and Origin headers to defend against DNS rebinding and cross-origin attacks.
	 *
	 * @param Request $request Incoming HTTP request.
	 * @return string|null Error message if invalid, null if valid.
	 * @since 1.8.0
	 */
	private function validate_origin_and_host( Request $request ): ?string {
		$site_url = (string) $this->config[ CoreConstants::SITE_URL ];
		$scheme   = (string) parse_url( $site_url, PHP_URL_SCHEME );
		$host     = $request->get_header( 'Host' );
		if ( null !== $host && ! Security::is_same_origin( $this->config, $scheme . '://' . $host ) ) {
			return 'Invalid Host header.';
		}

		$origin = $request->get_header( 'Origin' );
		if ( null !== $origin && ! Security::is_same_origin( $this->config, $origin ) ) {
			return 'Forbidden: Cross-origin request not allowed.';
		}

		return null;
	}

	/**
	 * Create an empty HTTP 202 Accepted response for notifications per MCP Streamable HTTP spec.
	 *
	 * @return array<string, mixed>
	 * @since 1.8.0
	 */
	private function notification_response(): array {
		return array(
			'status'  => 202,
			'headers' => array(
				'MCP-Protocol-Version' => Constants::PROTOCOL_VERSION,
			),
			'body'    => '',
		);
	}

	/**
	 * Create a success JSON-RPC response with protocol headers.
	 *
	 * @param mixed $id     JSON-RPC request ID.
	 * @param mixed $result Result payload.
	 * @return array<string, mixed>
	 * @since 1.8.0
	 */
	private function success_response( $id, $result ): array {
		return JsonResponse::raw(
			array(
				'jsonrpc' => '2.0',
				'id'      => $id,
				'result'  => $result,
			),
			200,
			array(
				'MCP-Protocol-Version' => Constants::PROTOCOL_VERSION,
			)
		);
	}

	/**
	 * Create an error JSON-RPC response with protocol headers.
	 *
	 * @param mixed                 $id            JSON-RPC request ID.
	 * @param int                   $code          Error code.
	 * @param string                $message       Error message.
	 * @param int                   $status        HTTP status code (default 200 for protocol errors).
	 * @param array<string, string> $extra_headers Optional additional HTTP headers.
	 * @param array<string, mixed>  $error_data    Optional structured error details.
	 * @return array<string, mixed>
	 * @since 1.8.0
	 */
	private function error_response(
		$id,
		int $code,
		string $message,
		int $status = 200,
		array $extra_headers = array(),
		array $error_data = array()
	): array {
		$headers = array_merge(
			array(
				'MCP-Protocol-Version' => Constants::PROTOCOL_VERSION,
			),
			$extra_headers
		);
		$error   = array(
			'code'    => $code,
			'message' => $message,
		);
		if ( $error_data ) {
			$error['data'] = $error_data;
		}

		return JsonResponse::raw(
			array(
				'jsonrpc' => '2.0',
				'id'      => $id,
				'error'   => $error,
			),
			$status,
			$headers
		);
	}

	/**
	 * Create an unauthorized 401 response with RFC 9728 metadata header.
	 *
	 * @param mixed $id JSON-RPC request ID.
	 * @return array<string, mixed>
	 * @since 1.8.0
	 */
	private function unauthorized_response( $id ): array {
		return $this->error_response(
			$id,
			Constants::MCP_UNAUTHORIZED,
			'Unauthorized: Valid Bearer token required.',
			401,
			array( 'WWW-Authenticate' => $this->bearer_challenge( implode( ' ', Constants::DEFAULT_SCOPES ) ) )
		);
	}

	/** Build the challenge clients use for discovery and scope requests. */
	private function bearer_challenge( string $scope ): string {
		$resource = $this->authorization->resource_url();
		$metadata = Security::extract_origin( $resource ) . Constants::RESOURCE_METADATA_PATH . parse_url( $resource, PHP_URL_PATH );
		return sprintf( 'Bearer resource_metadata="%s", scope="%s"', $metadata, $scope );
	}

	/** Check the most specific media range applicable to a JSON response. */
	private static function accepts_json( string $header ): bool {
		$qualities = array();
		foreach ( explode( ',', strtolower( $header ) ) as $range ) {
			$parts              = array_map( 'trim', explode( ';', $range ) );
			$type               = array_shift( $parts );
			$qualities[ $type ] = 1.0;
			foreach ( $parts as $parameter ) {
				if ( str_starts_with( $parameter, 'q=' ) ) {
					$qualities[ $type ] = (float) substr( $parameter, 2 );
				}
			}
		}
		return ( $qualities['application/json'] ?? $qualities['application/*'] ?? $qualities['*/*'] ?? 0.0 ) > 0.0;
	}
}
