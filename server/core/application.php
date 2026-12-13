<?php
/**
 * Application bootstrap and route registration.
 *
 * Wires the Router, technical services, domain services, and all controllers together,
 * dispatches the incoming request, and sends the final HTTP response.
 *
 * @package PeakURL\Core
 * @since 1.0.0
 */

declare(strict_types=1);

namespace PeakURL\Core;

use PeakURL\Api\LinksApi;
use PeakURL\Api\SettingsApi;
use PeakURL\Api\UsersApi;
use PeakURL\Core\Auth\Authorization;
use PeakURL\Core\Auth\Roles;
use PeakURL\Core\Config\Constants;
use PeakURL\Core\Config\Environment;
use PeakURL\Core\Errors\ApiException;
use PeakURL\Core\Scheduler\BackgroundRunner;
use PeakURL\Core\Scheduler\Scheduler;
use PeakURL\Core\Scheduler\SchedulerFactory;
use PeakURL\Core\Security\Security;
use PeakURL\Features\Analytics\Controller as AnalyticsController;
use PeakURL\Features\Analytics\Repository as AnalyticsRepository;
use PeakURL\Features\Analytics\Service as AnalyticsService;
use PeakURL\Features\Auth\Controller as AuthController;
use PeakURL\Features\Auth\Credentials as AuthCredentials;
use PeakURL\Features\Auth\Service as AuthService;
use PeakURL\Features\Auth\Validator as AuthValidator;
use PeakURL\Features\Links\Controller as LinksController;
use PeakURL\Features\Links\Health\Checker;
use PeakURL\Features\Links\Health\Context as HealthContext;
use PeakURL\Features\Links\Health\Probe as HealthProbe;
use PeakURL\Features\Links\Health\Resolver as HealthResolver;
use PeakURL\Features\Links\Repository as LinksRepository;
use PeakURL\Features\Links\Service as LinksService;
use PeakURL\Features\Links\Validator as LinksValidator;
use PeakURL\Features\Mcp\Authorization as McpAuthorization;
use PeakURL\Features\Mcp\Controller as McpController;
use PeakURL\Features\Mcp\Constants as McpConstants;
use PeakURL\Features\Mcp\Service as McpService;
use PeakURL\Features\Roles\Controller as RolesController;
use PeakURL\Features\Roles\Service as RolesService;
use PeakURL\Features\Settings\Controller as SettingsController;
use PeakURL\Features\Settings\Service as SettingsService;
use PeakURL\Features\Settings\Validator as SettingsValidator;
use PeakURL\Features\System\Controller as SystemController;
use PeakURL\Features\System\Service as SystemService;
use PeakURL\Features\Users\Controller as UsersController;
use PeakURL\Features\Users\Service as UsersService;
use PeakURL\Features\Users\Validator as UsersValidator;
use PeakURL\Features\Webhooks\Controller as WebhooksController;
use PeakURL\Features\Webhooks\Service as WebhooksService;
use PeakURL\Features\Webhooks\Validator as WebhooksValidator;
use PeakURL\Http\JsonResponse;
use PeakURL\Http\Request;
use PeakURL\Http\Router;
use PeakURL\Services\Cache\CacheManager;
use PeakURL\Services\Captcha;
use PeakURL\Services\Crypto;
use PeakURL\Services\Database\Connection;
use PeakURL\Services\Database\PeakURL_DB;
use PeakURL\Services\Database\Schema as DatabaseSchema;
use PeakURL\Services\Favicon;
use PeakURL\Services\Geoip;
use PeakURL\Services\I18n;
use PeakURL\Services\Install\Initializer;
use PeakURL\Services\Mailer;
use PeakURL\Services\Notifications;
use PeakURL\Services\SocialPreview;
use PeakURL\Services\Totp;

// If this file is called directly, abort.
if ( ! defined( 'ABSPATH' ) ) {
	exit( 'Direct access forbidden.' );
}

/**
 * Main application kernel.
 *
 * Instantiated in `public/index.php` after the Composer autoloader
 * has been required and the configuration loaded.
 *
 * @since 1.0.0
 */
class Application {

	/** @var Router HTTP route dispatcher. */
	private Router $router;

	/** @var Connection Database connection manager. */
	private Connection $connection;

	/** @var I18n I18n service. */
	private I18n $i18n_service;

	/** @var array<string, mixed> Merged runtime configuration. */
	private array $config;

	/** @var Scheduler Background job scheduler instance. */
	private Scheduler $scheduler;

	/** @var BackgroundRunner Background execution runner instance. */
	private BackgroundRunner $background_runner;

	/**
	 * Initialize the application, create services, and register routes.
	 *
	 * @param Connection           $connection     Database connection manager.
	 * @param array<string, mixed> $config         Merged runtime configuration.
	 * @param Checker|null         $health_checker Optional destination health checker.
	 * @param callable|null        $logger         Optional logging callback for CLI progress.
	 * @since 1.0.0
	 */
	public function __construct(
		Connection $connection,
		array $config,
		?Checker $health_checker = null,
		?callable $logger = null
	) {
		$this->router     = new Router();
		$this->connection = $connection;
		$this->config     = $config;

		if ( null === $health_checker ) {
			$health_context  = new HealthContext( $config );
			$health_resolver = new HealthResolver();
			$health_probe    = new HealthProbe( $health_context );
			$health_checker  = new Checker( $health_resolver, $health_probe );
		}

		$db             = new PeakURL_DB( $connection );
		$schema_path    = Environment::get_instance()->get_database_schema_path();
		$crypto_service = new Crypto( $config );
		$schema         = new DatabaseSchema( $connection, $schema_path );

		$settings_api = new SettingsApi( $db );
		\PeakURL\Core\Plugins\Loader::bootstrap( $this->config, $this->connection, $settings_api );
		$users_api              = new UsersApi( $db );
		$cache                  = CacheManager::current( $config, $settings_api );
		$cache_service          = $cache->driver;
		$links_api              = new LinksApi( $db, $cache->links );
		$this->i18n_service     = new I18n( $config, $settings_api );
		$geoip_service          = new Geoip( $config, $settings_api, $crypto_service );
		$mailer_service         = new Mailer( $config, $settings_api, $crypto_service );
		$notifications_service  = new Notifications();
		$captcha_service        = new Captcha( $config, $settings_api, $crypto_service );
		$social_preview_service = new SocialPreview( $config, $settings_api );
		$favicon_service        = new Favicon( $config, $settings_api );
		$roles                  = new Roles( $settings_api, $users_api );
		$authorization          = new Authorization( $roles );

		$registration     = new \PeakURL\Services\License\Registration( $db, $config );
		$auth_credentials = new AuthCredentials( $db );
		$auth_validator   = new AuthValidator();
		$totp             = new Totp();
		$auth_service     = new AuthService(
			$db,
			$users_api,
			$auth_credentials,
			$auth_validator,
			$totp,
			$notifications_service,
			$crypto_service,
			$roles,
			$authorization,
			$geoip_service,
			$config,
			$registration
		);
		$webhooks_service = new WebhooksService(
			$db,
			new WebhooksValidator(),
			$auth_service,
			$roles,
			$authorization,
			$config,
			$crypto_service
		);
		$auth_service->set_webhooks_service( $webhooks_service );
		$analytics_repository = new AnalyticsRepository(
			$db,
			$settings_api,
			$geoip_service,
			$roles,
			$authorization,
			$webhooks_service,
			null,
			$config
		);
		$analytics_service    = new AnalyticsService(
			$analytics_repository,
			$db,
			$auth_service,
			$roles,
			$authorization,
			$config,
			$links_api
		);
		$users_service        = new UsersService(
			$db,
			$users_api,
			$auth_service,
			$analytics_service,
			new UsersValidator(),
			$roles,
			$authorization,
			$social_preview_service,
			$webhooks_service,
			$links_api
		);
		$links_repository     = new LinksRepository(
			$db,
			$links_api,
			$authorization
		);
		$links_validator      = new LinksValidator();
		$links_service        = new LinksService(
			$links_repository,
			$links_validator,
			$settings_api,
			$auth_service,
			$analytics_service,
			$webhooks_service,
			$social_preview_service,
			$captcha_service,
			$roles,
			$authorization,
			$config,
			$health_checker
		);
		$analytics_repository->set_link_formatter( array( $links_service, 'format_url' ) );
		$analytics_service->set_links_service( $links_service );
		$settings_service = new SettingsService(
			$db,
			$connection,
			$schema,
			$cache_service,
			new SettingsValidator(),
			$settings_api,
			$auth_service,
			$this->i18n_service,
			$favicon_service,
			$social_preview_service,
			$captcha_service,
			$geoip_service,
			$mailer_service,
			$notifications_service,
			$roles,
			$authorization,
			$config,
			$links_api
		);
		$update_manager   = new \PeakURL\Services\Update\Manager(
			$config,
			$settings_api,
			$db,
			$schema
		);
		$scheduler        = SchedulerFactory::create(
			$db,
			$config,
			$settings_api,
			$cache_service,
			$geoip_service,
			$webhooks_service,
			$update_manager,
			$health_checker,
			$registration,
			$logger,
			$links_api,
			$auth_service,
			$links_service,
			$analytics_service
		);
		$links_service->set_scheduler( $scheduler );
		$this->scheduler   = $scheduler;
		$background_runner = new BackgroundRunner(
			$scheduler,
			$webhooks_service,
			$settings_api
		);
		$webhooks_service->set_background_runner( $background_runner );
		$links_service->set_background_runner( $background_runner );
		$this->background_runner = $background_runner;
		$system_service          = new SystemService(
			$db,
			$connection,
			$auth_service,
			$settings_api,
			$geoip_service,
			$mailer_service,
			$schema,
			$this->i18n_service,
			$roles,
			$authorization,
			$config,
			$scheduler,
			$update_manager
		);
		$roles_service           = new RolesService(
			$roles,
			$auth_service,
			$users_api
		);
		$mcp_authorization       = new McpAuthorization(
			$settings_api,
			$users_api,
			$roles,
			$config,
			$registration
		);
		$auth_service->set_mcp_authorization( $mcp_authorization );
		$mcp_service    = new McpService(
			$mcp_authorization,
			$links_service,
			$analytics_service,
			$config,
			$registration
		);
		$mcp_controller = new McpController(
			$mcp_service,
			$mcp_authorization,
			$auth_service,
			$authorization,
			$config
		);

		$this->register_routes(
			$auth_service,
			$users_service,
			$roles_service,
			$links_service,
			$analytics_service,
			$webhooks_service,
			$settings_service,
			$system_service,
			$captcha_service,
			$mcp_controller
		);
	}

	/**
	 * Return the configured router instance.
	 *
	 * @return Router
	 * @since 1.6.4
	 */
	public function get_router(): Router {
		return $this->router;
	}

	/**
	 * Return the background job scheduler instance.
	 *
	 * @return Scheduler
	 * @since 1.7.1
	 */
	public function get_scheduler(): Scheduler {
		return $this->scheduler;
	}

	/**
	 * Return the background runner instance.
	 *
	 * @return BackgroundRunner
	 * @since 1.7.1
	 */
	public function get_background_runner(): BackgroundRunner {
		return $this->background_runner;
	}

	/**
	 * Dispatch the current HTTP request and send the response.
	 *
	 * Catches ApiException for structured error responses and generic
	 * \Throwable for unexpected failures.
	 *
	 * @return void
	 * @since 1.0.0
	 */
	public function run(): void {
		$request = Request::from_globals();

		try {
			$this->validate_request_origin( $request );
			Initializer::bootstrap_site( $this->connection, $this->config, $this->i18n_service );

			if ( $this->is_admin_request( $request ) ) {
				/**
				 * Fires during dashboard API initialization.
				 *
				 * Custom PHP can use this hook for dashboard-only request setup.
				 *
				 * @since 1.2.2
				 */
				\do_action( 'admin_init' );
			}

			$response = $this->dispatch_request( $request );

			if ( ! is_array( $response ) ) {
				$response = JsonResponse::error(
					'Expected array response from router, received: ' .
					$this->get_debug_type( $response ) .
					'.',
				);
			}
		} catch ( ApiException $exception ) {
			$response = JsonResponse::error(
				$exception->getMessage(),
				$exception->get_status(),
				$exception->get_data(),
			);
		} catch ( \Throwable $exception ) {
			if ( ! empty( $this->config[ Constants::DEBUG ] ) ) {
				error_log( (string) $exception );
			}

			$is_dev = 'development' === ( $this->config[ Constants::ENV ] ?? 'production' )
				|| ! empty( $this->config[ Constants::DEBUG ] );

			$message = $is_dev
				? $exception->getMessage()
				: __(
					'An internal server error occurred. Please try again or contact support if the issue persists.',
					'peakurl',
				);

			$data = $is_dev
				? array(
					'exception' => $exception->getMessage(),
					'file'      => $exception->getFile(),
					'line'      => $exception->getLine(),
					'trace'     => $exception->getTraceAsString(),
				)
				: array();

			$response = JsonResponse::error(
				$message,
				500,
				$data,
			);
		}

		$response = $this->format_public_error_response( $response, $request );

		$this->send_response( $response, $request );
		// Only a successful dashboard session check may dispatch installation after the response.
		$deferred = array( SchedulerFactory::VERSION_CHECK_JOB );
		if ( ! $this->is_admin_request( $request ) || str_starts_with( $request->get_path(), Constants::API_BASE_PATH . '/system/cron' ) ) {
			$deferred[] = SchedulerFactory::LICENSE_VALIDATION_JOB;
		} elseif ( Constants::API_BASE_PATH . '/users/me' === $request->get_path()
			&& 'GET' === $request->get_method() && 200 === $response['status']
			&& $request->get_cookie( $this->config[ Constants::SESSION_COOKIE_NAME ] ?? Constants::DEFAULT_SESSION_COOKIE_NAME, '' )
			&& ! $request->get_header( 'Authorization', '' )
		) {
			$deferred = array();
		}
		$this->background_runner->dispatch_post_response( deferred_jobs: $deferred );
	}

	/**
	 * Adapt browser failures while preserving API responses, status, and headers.
	 *
	 * @param array<string, mixed> $response Structured handler response.
	 * @param Request              $request  Original request.
	 * @return array<string, mixed> Browser HTML or the unchanged response.
	 */
	private function format_public_error_response( array $response, Request $request ): array {
		// Browser-facing failures share the public status layout; API contracts stay JSON.
		$status = (int) ( $response['status'] ?? 200 );
		$is_api = Request::is_api_path( $request->get_path() );
		if ( ! $is_api && $status >= 400 && is_array( $response['body'] ?? null ) ) {
			$debug               = 'development' === ( $this->config[ Constants::ENV ] ?? 'production' )
				|| ! empty( $this->config[ Constants::DEBUG ] );
			$headers             = $response['headers'] ?? array();
			$response            = JsonResponse::text(
				\PeakURL\Services\StatusPage::render_http_error(
					$status,
					$request->get_base_path(),
					$debug ? (string) ( $response['body']['message'] ?? '' ) : '',
				),
				$status,
				'text/html; charset=utf-8',
			);
			$response['headers'] = array_merge( $headers, $response['headers'] );
		}

		return $response;
	}

	/**
	 * Dispatch the API request through WordPress-style REST hooks.
	 *
	 * @param Request $request Incoming request.
	 * @return array<string, mixed> Structured response.
	 * @since 1.2.2
	 */
	private function dispatch_request( Request $request ): array {
		/**
		 * Filters the response before the API request is dispatched.
		 *
		 * Returning an array short-circuits route dispatch. Return null to let
		 * PeakURL dispatch the request through the registered router.
		 *
		 * @since 1.2.2
		 *
		 * @param array<string, mixed>|null $response   Pre-dispatch response.
		 * @param Request                   $request    Incoming request.
		 * @param Router                    $router     API router.
		 */
		$pre_dispatch = \apply_filters(
			'rest_pre_dispatch',
			null,
			$request,
			$this->router,
		);

		if ( is_array( $pre_dispatch ) ) {
			$response = $pre_dispatch;
		} else {
			/**
			 * Fires immediately before an API request is dispatched.
			 *
			 * @since 1.2.2
			 *
			 * @param Request $request Incoming request.
			 * @param Router  $router  API router.
			 */
			\do_action(
				'rest_request_before_dispatch',
				$request,
				$this->router,
			);

			$response = $this->router->dispatch( $request );
		}

		/**
		 * Filters the response after the API request has been dispatched.
		 *
		 * @since 1.2.2
		 *
		 * @param array<string, mixed> $response Structured response.
		 * @param Request              $request  Incoming request.
		 * @param Router               $router   API router.
		 */
		$response = \apply_filters(
			'rest_post_dispatch',
			$response,
			$request,
			$this->router,
		);

		return is_array( $response ) ? $response : JsonResponse::error(
			'Expected array response from rest_post_dispatch, received: ' .
			$this->get_debug_type( $response ) .
			'.',
		);
	}

	/**
	 * Determine whether the current request belongs to the dashboard API.
	 *
	 * @param Request $request Incoming request.
	 * @return bool
	 * @since 1.2.2
	 */
	private function is_admin_request( Request $request ): bool {
		$path     = $request->get_path();
		$api_path = Constants::API_BASE_PATH;

		return $api_path === $path || 0 === strpos( $path, $api_path . '/' );
	}

	/**
	 * Reject cross-origin browser mutations before route dispatch.
	 *
	 * API clients with Bearer token authentication, browser extensions, and
	 * clients without browser Origin/Referer headers are allowed; browser session
	 * writes must come from the configured site origin.
	 *
	 * @param Request $request Incoming request.
	 * @return void
	 *
	 * @throws ApiException When a mutating browser request is cross-origin.
	 * @since 1.1.1
	 */
	private function validate_request_origin( Request $request ): void {
		if ( in_array( $request->get_method(), array( 'GET', 'HEAD', 'OPTIONS' ), true ) ) {
			return;
		}

		$authorization = trim( (string) $request->get_header( 'Authorization', '' ) );

		if ( '' !== $authorization && preg_match( '/^Bearer\s+/i', $authorization ) ) {
			return;
		}

		$origin = Security::get_request_origin( $request );

		if (
			null === $origin ||
			Security::is_same_origin( $this->config, $origin ) ||
			Security::is_extension_origin( $origin )
		) {
			return;
		}

		throw new ApiException(
			__( 'Request origin is not allowed.', 'peakurl' ),
			403,
		);
	}

	/**
	 * Register all API and catch-all routes on the router.
	 *
	 * Maps HTTP verb + path pairs to the appropriate controller handler method.
	 *
	 * @param AuthService      $auth_service      Auth service.
	 * @param UsersService     $users_service     Users service.
	 * @param LinksService     $links_service     Links service.
	 * @param AnalyticsService $analytics_service Analytics service.
	 * @param WebhooksService  $webhooks_service  Webhooks service.
	 * @param SettingsService  $settings_service  Settings service.
	 * @param SystemService    $system_service    System service.
	 * @param Captcha          $captcha_service   Captcha service.
	 * @param McpController    $mcp_controller    MCP controller.
	 * @return void
	 * @since 1.0.0
	 */
	private function register_routes(
		AuthService $auth_service,
		UsersService $users_service,
		RolesService $roles_service,
		LinksService $links_service,
		AnalyticsService $analytics_service,
		WebhooksService $webhooks_service,
		SettingsService $settings_service,
		SystemService $system_service,
		Captcha $captcha_service,
		McpController $mcp_controller
	): void {
		$auth      = new AuthController( $auth_service, $captcha_service );
		$users     = new UsersController( $users_service );
		$roles     = new RolesController( $roles_service );
		$urls      = new LinksController( $links_service );
		$analytics = new AnalyticsController( $analytics_service );
		$webhooks  = new WebhooksController( $webhooks_service );
		$settings  = new SettingsController( $settings_service );
		$system    = new SystemController( $system_service );

		$this->register_core_routes( $settings );
		$this->register_auth_routes( $auth );
		$this->register_user_routes( $users );
		$this->register_role_routes( $roles );
		$this->register_url_routes( $urls );
		$this->register_analytics_routes( $analytics );
		$this->register_webhook_routes( $webhooks );
		$this->register_settings_routes( $settings );
		$this->register_system_routes( $system );
		$this->register_mcp_routes( $mcp_controller );

		/**
		 * Fires after built-in API routes have been registered.
		 *
		 * Custom PHP can register additional routes on the shared router.
		 *
		 * @since 1.2.2
		 *
		 * @param Router      $router      API router.
		 * @param Application $application Current application instance.
		 */
		\do_action( 'rest_api_init', $this->router, $this );

		$this->register_redirect_routes( $urls );
	}

	/**
	 * Register health and dashboard data routes.
	 *
	 * @param SettingsController $settings Settings controller.
	 * @return void
	 * @since 1.1.1
	 */
	private function register_core_routes( SettingsController $settings ): void {
		$this->add_routes(
			array(
				array( 'get', '/health', array( $this, 'health' ) ),
				array( 'get', '/system/i18n', array( $settings, 'i18n' ) ),
			)
		);
	}

	/**
	 * Register authentication and account-security routes.
	 *
	 * @param AuthController $auth Authentication controller.
	 * @return void
	 * @since 1.1.1
	 */
	private function register_auth_routes( AuthController $auth ): void {
		$this->add_routes(
			array(
				array( 'post', '/auth/register', array( $auth, 'register' ) ),
				array( 'post', '/auth/verify-email', array( $auth, 'verify_email' ) ),
				array( 'post', '/auth/resend-verification', array( $auth, 'resend_verification' ) ),
				array( 'post', '/auth/login', array( $auth, 'login' ) ),
				array( 'post', '/auth/login/verify', array( $auth, 'verify_two_factor_login' ) ),
				array( 'post', '/auth/logout', array( $auth, 'logout' ) ),
				array( 'post', '/auth/forgot-password', array( $auth, 'forgot_password' ) ),
				array( 'get', '/auth/reset-password/{token}', array( $auth, 'validate_reset_token' ) ),
				array( 'post', '/auth/reset-password/{token}', array( $auth, 'reset_password' ) ),
				array( 'post', '/auth/api-key', array( $auth, 'generate_api_key' ) ),
				array( 'delete', '/auth/api-key/{id}', array( $auth, 'delete_api_key' ) ),
				array( 'get', '/auth/security', array( $auth, 'get_security' ) ),
				array( 'post', '/auth/security/two-factor/setup', array( $auth, 'start_two_factor_setup' ) ),
				array( 'post', '/auth/security/two-factor/verify', array( $auth, 'verify_two_factor' ) ),
				array( 'post', '/auth/security/two-factor/disable', array( $auth, 'disable_two_factor' ) ),
				array( 'post', '/auth/security/two-factor/backup-codes', array( $auth, 'regenerate_backup_codes' ) ),
				array( 'post', '/auth/security/backup-codes/download', array( $auth, 'download_backup_codes' ) ),
				array( 'delete', '/auth/security/sessions', array( $auth, 'revoke_other_sessions' ) ),
				array( 'delete', '/auth/security/sessions/{id}', array( $auth, 'revoke_session' ) ),
			)
		);
	}

	/**
	 * Register user-management routes.
	 *
	 * @param UsersController $users Users controller.
	 * @return void
	 * @since 1.1.1
	 */
	private function register_user_routes( UsersController $users ): void {
		$this->add_routes(
			array(
				array( 'get', '/users', array( $users, 'index' ) ),
				array( 'post', '/users', array( $users, 'create' ) ),
				array( 'get', '/users/me', array( $users, 'me' ) ),
				array( 'put', '/users/me', array( $users, 'update_me' ) ),
				array( 'put', '/users/{username}', array( $users, 'update' ) ),
				array( 'delete', '/users/{username}', array( $users, 'delete' ) ),
			)
		);
	}

	/**
	 * Register role and capability management routes.
	 *
	 * @param RolesController $roles Roles controller.
	 * @return void
	 * @since 1.7.2
	 */
	private function register_role_routes( RolesController $roles ): void {
		$this->add_routes(
			array(
				array( 'get', '/roles', array( $roles, 'index' ) ),
				array( 'post', '/roles', array( $roles, 'create' ) ),
				array( 'put', '/roles/{role}', array( $roles, 'update' ) ),
				array( 'patch', '/roles/{role}', array( $roles, 'update' ) ),
				array( 'post', '/roles/{role}/reset', array( $roles, 'reset' ) ),
				array( 'delete', '/roles/{role}', array( $roles, 'delete' ) ),
			)
		);
	}

	/**
	 * Register short-link CRUD and import/export routes.
	 *
	 * @param LinksController $urls URLs controller.
	 * @return void
	 * @since 1.1.1
	 */
	private function register_url_routes( LinksController $urls ): void {
		$this->add_routes(
			array(
				array( 'get', '/urls', array( $urls, 'index' ) ),
				array( 'get', '/urls/export', array( $urls, 'export' ) ),
				array( 'get', '/urls/{id}', array( $urls, 'show' ) ),
				array( 'post', '/urls', array( $urls, 'create' ) ),
				array( 'post', '/urls/bulk', array( $urls, 'bulk_create' ) ),
				array( 'post', '/urls/restore', array( $urls, 'bulk_restore' ) ),
				array( 'post', '/urls/{id}/restore', array( $urls, 'restore' ) ),
				array( 'post', '/urls/{id}/health-check', array( $urls, 'health_check' ) ),
				array( array( 'post', 'put' ), '/urls/{id}', array( $urls, 'update' ) ),
				array( 'delete', '/urls', array( $urls, 'clear' ) ),
				array( 'delete', '/urls/trash', array( $urls, 'empty_trash' ) ),
				array( 'delete', '/urls/bulk', array( $urls, 'bulk_delete' ) ),
				array( 'delete', '/urls/{id}', array( $urls, 'delete' ) ),
			)
		);
	}

	/**
	 * Register analytics routes.
	 *
	 * @param AnalyticsController $analytics Analytics controller.
	 * @return void
	 * @since 1.1.1
	 */
	private function register_analytics_routes( AnalyticsController $analytics ): void {
		$this->add_routes(
			array(
				array( 'get', '/analytics', array( $analytics, 'index' ) ),
				array( 'get', '/analytics/activity', array( $analytics, 'activity' ) ),
				array( 'get', '/analytics/recent-clicks', array( $analytics, 'recent_clicks' ) ),
				array( 'get', '/analytics/activity/history', array( $analytics, 'history' ) ),
				array( 'post', '/analytics/activity/{id}/restore', array( $analytics, 'restore_link' ) ),
				array( 'delete', '/analytics/activity', array( $analytics, 'clear' ) ),
				array( 'delete', '/analytics/activity/bulk', array( $analytics, 'bulk_delete' ) ),
				array( 'delete', '/analytics/activity/{id}', array( $analytics, 'delete' ) ),
				array( 'get', '/analytics/url/{id}/location', array( $analytics, 'location' ) ),
				array( 'get', '/analytics/url/{id}/stats', array( $analytics, 'stats' ) ),
			)
		);
	}

	/**
	 * Register webhook routes.
	 *
	 * @param WebhooksController $webhooks Webhooks controller.
	 * @return void
	 * @since 1.1.1
	 */
	private function register_webhook_routes( WebhooksController $webhooks ): void {
		$this->add_routes(
			array(
				array( 'get', '/webhooks', array( $webhooks, 'index' ) ),
				array( 'get', '/webhooks/events', array( $webhooks, 'events' ) ),
				array( 'post', '/webhooks', array( $webhooks, 'create' ) ),
				array( 'post', '/webhooks/test', array( $webhooks, 'test' ) ),
				array( 'post', '/webhooks/{id}/test', array( $webhooks, 'test' ) ),
				array( 'post', '/webhooks/{id}/rotate-secret', array( $webhooks, 'rotate_secret' ) ),
				array( 'get', '/webhooks/{id}/deliveries', array( $webhooks, 'deliveries' ) ),
				array( 'post', '/webhooks/{id}/deliveries/{delivery_id}/retry', array( $webhooks, 'retry_delivery' ) ),
				array( 'delete', '/webhooks/{id}/deliveries/{delivery_id}', array( $webhooks, 'delete_delivery' ) ),
				array( 'delete', '/webhooks/{id}/deliveries', array( $webhooks, 'clear_deliveries' ) ),
				array( 'put', '/webhooks/{id}', array( $webhooks, 'update' ) ),
				array( 'delete', '/webhooks/{id}', array( $webhooks, 'delete' ) ),
			)
		);
	}

	/**
	 * Register settings and configuration routes.
	 *
	 * @param SettingsController $settings Settings controller.
	 * @return void
	 * @since 1.1.1
	 */
	private function register_settings_routes( SettingsController $settings ): void {
		$this->add_routes(
			array(
				array( 'get', '/system/general', array( $settings, 'general' ) ),
				array( 'post', '/system/general', array( $settings, 'update_general' ) ),
				array( 'get', '/system/cache', array( $settings, 'cache_status' ) ),
				array( 'post', '/system/cache', array( $settings, 'cache_update' ) ),
				array( 'post', '/system/cache/clear', array( $settings, 'cache_clear' ) ),
				array( 'get', '/system/captcha', array( $settings, 'captcha_status' ) ),
				array( 'post', '/system/captcha', array( $settings, 'captcha_update' ) ),
				array( 'get', '/system/geoip', array( $settings, 'geoip_status' ) ),
				array( 'post', '/system/geoip', array( $settings, 'geoip_update' ) ),
				array( 'post', '/system/geoip/download', array( $settings, 'geoip_download' ) ),
				array( 'get', '/system/mail', array( $settings, 'mail_status' ) ),
				array( 'post', '/system/mail', array( $settings, 'mail_update' ) ),
				array( 'post', '/system/mail/test', array( $settings, 'mail_test' ) ),
			)
		);
	}

	/**
	 * Register system notices, diagnostics, and updater routes.
	 *
	 * @param SystemController $system System controller.
	 * @return void
	 * @since 1.1.1
	 */
	private function register_system_routes( SystemController $system ): void {
		$this->add_routes(
			array(
				array( 'get', '/system/notices', array( $system, 'notices' ) ),
				array( 'get', '/system/status', array( $system, 'status' ) ),
				array( 'get', '/system/plugins', array( $system, 'plugins' ) ),
				array( 'get', '/plugins', array( $system, 'plugins' ) ),
				array( 'post', '/system/plugins/activate', array( $system, 'activate_plugin' ) ),
				array( 'post', '/system/plugins/deactivate', array( $system, 'deactivate_plugin' ) ),
				array( 'post', '/system/plugins/delete', array( $system, 'delete_plugin' ) ),
				array( 'post', '/system/plugins/upload', array( $system, 'upload_plugin' ) ),
				array( 'post', '/system/plugins/install', array( $system, 'install_directory_plugin' ) ),
				array( 'get', '/system/plugins/extensions', array( $system, 'plugin_extensions' ) ),
				array( 'get', '/system/plugins/{slug}/page/{pageId}', array( $system, 'get_plugin_page' ) ),
				array( 'get', '/system/plugins/{slug}/settings', array( $system, 'get_plugin_settings' ) ),
				array( 'post', '/system/plugins/{slug}/settings', array( $system, 'update_plugin_settings' ) ),
				array( 'post', '/system/plugins/{slug}/actions/{actionId}', array( $system, 'dispatch_plugin_action' ) ),
				array( 'get', '/system/plugins/{slug}/assets/{assetPath:+}', array( $system, 'serve_plugin_asset' ) ),
				array( 'get', '/system/license', array( $system, 'license_status' ) ),
				array( 'post', '/system/license/activate', array( $system, 'activate_license' ) ),
				array( 'post', '/system/license/deactivate', array( $system, 'deactivate_license' ) ),
				array( 'get', '/system/update', array( $system, 'update_status' ) ),
				array( 'post', '/system/update/check', array( $system, 'update_check' ) ),
				array( 'post', '/system/update/apply', array( $system, 'update_apply' ) ),
				array( 'post', '/system/update/reinstall', array( $system, 'update_reinstall' ) ),
				array( 'post', '/system/update/database', array( $system, 'upgrade_database' ) ),
				array( 'get', '/system/cron', array( $system, 'cron_status' ) ),
				array( 'post', '/system/cron/run', array( $system, 'cron_run_now' ) ),
				array( 'post', '/system/cron/run/{id}', array( $system, 'cron_run_now' ) ),
				array( 'post', '/system/cron/settings', array( $system, 'cron_settings_update' ) ),
				array( 'put', '/system/cron/settings', array( $system, 'cron_settings_update' ) ),
				array( 'delete', '/system/cron/history', array( $system, 'cron_clear_history' ) ),
				array( 'post', '/system/cron/history/clear', array( $system, 'cron_clear_history' ) ),
				array( 'patch', '/system/cron/jobs/{id}', array( $system, 'cron_job_update' ) ),
				array( 'post', '/system/cron/jobs/{id}', array( $system, 'cron_job_update' ) ),
				array( 'post', '/system/cron/jobs/{id}/reset', array( $system, 'cron_job_reset' ) ),
			)
		);
	}

	/**
	 * Register Model Context Protocol (MCP) and OAuth integration routes.
	 *
	 * @param McpController $mcp MCP controller.
	 * @return void
	 * @since 1.8.0
	 */
	private function register_mcp_routes( McpController $mcp ): void {
		// Both well-known prefixes precede the installation path, even for nested mounts.
		$mount = rtrim( (string) parse_url( (string) ( $this->config[ Constants::SITE_URL ] ?? '' ), PHP_URL_PATH ), '/' );

		// Public protocol and OAuth discovery / token endpoints (no API prefix).
		$this->add_routes(
			array(
				array( 'post', Constants::MCP_PATH, array( $mcp, 'handle_mcp' ) ),
				array( 'get', Constants::MCP_PATH, array( $mcp, 'handle_mcp_get' ) ),
				array( 'get', McpConstants::RESOURCE_METADATA_PATH . $mount . Constants::MCP_PATH, array( $mcp, 'oauth_protected_resource_metadata' ) ),
				array( 'get', McpConstants::RESOURCE_METADATA_PATH, array( $mcp, 'oauth_protected_resource_metadata' ) ),
				array( 'get', McpConstants::ISSUER_METADATA_PATH . $mount, array( $mcp, 'oauth_authorization_server_metadata' ) ),
				array( 'get', '/oauth/authorize', array( $mcp, 'oauth_authorize' ) ),
				array( 'post', '/oauth/authorize', array( $mcp, 'oauth_authorize_submit' ) ),
				array( 'post', '/oauth/token', array( $mcp, 'oauth_token' ) ),
				array( 'post', '/oauth/revoke', array( $mcp, 'oauth_revoke' ) ),
			),
			''
		);

		// Authenticated dashboard management endpoints (/api/v1 prefix).
		$this->add_routes(
			array(
				array( 'get', '/system/mcp/settings', array( $mcp, 'get_settings' ) ),
				array( 'put', '/system/mcp/settings', array( $mcp, 'update_settings' ) ),
				array( 'get', '/system/mcp/connections', array( $mcp, 'list_connections' ) ),
				array( 'delete', '/system/mcp/connections/{id}', array( $mcp, 'revoke_connection' ) ),
				array( 'post', '/system/mcp/connections/revoke-all', array( $mcp, 'revoke_all_connections' ) ),
				array( 'get', '/system/mcp/tools', array( $mcp, 'list_tools' ) ),
			)
		);
	}

	/**
	 * Register public short-link redirect catch-all routes.
	 *
	 * @param LinksController $urls URLs controller.
	 * @return void
	 * @since 1.1.1
	 */
	private function register_redirect_routes( LinksController $urls ): void {
		$this->add_routes(
			array(
				array( array( 'get', 'head', 'post' ), '/{id}', array( $urls, 'redirect' ) ),
				array( array( 'get', 'head', 'post' ), '/{id}/', array( $urls, 'redirect' ) ),
			),
			''
		);
	}

	/**
	 * Register a compact route map on the router.
	 *
	 * Dashboard API routes use the public API base by default. Public routes
	 * can pass an empty prefix to register directly at the site root.
	 *
	 * @param array<int, array{0: string|array<int, string>, 1: string, 2: callable}> $routes      Route definitions.
	 * @param string                                                                  $path_prefix Optional route path prefix.
	 * @return void
	 * @since 1.1.1
	 */
	private function add_routes(
		array $routes,
		string $path_prefix = Constants::API_BASE_PATH
	): void {
		foreach ( $routes as $route ) {
			list( $methods, $path, $handler ) = $route;

			$methods = is_array( $methods ) ? $methods : array( $methods );
			$path    = $this->prefix_route_path(
				(string) $path,
				$path_prefix,
			);

			foreach ( $methods as $method_name ) {
				$this->router->add_route( (string) $method_name, $path, $handler );
			}
		}
	}

	/**
	 * Prefix a route path while preserving root-relative route syntax.
	 *
	 * @param string $path        Route path.
	 * @param string $path_prefix Optional route path prefix.
	 * @return string Prefixed route path.
	 * @since 1.2.2
	 */
	private function prefix_route_path( string $path, string $path_prefix = '' ): string {
		$path = '/' . ltrim( $path, '/' );

		if ( '' === $path_prefix ) {
			return $path;
		}

		return rtrim( '/' . trim( $path_prefix, '/' ), '/' ) . $path;
	}

	/**
	 * Get a stable debug type label for unexpected values.
	 *
	 * @param mixed $value Value to inspect.
	 * @return string Type name.
	 * @since 1.1.2
	 */
	private function get_debug_type( $value ): string {
		if ( is_object( $value ) ) {
			return get_class( $value );
		}

		return gettype( $value );
	}

	/**
	 * Health-check endpoint handler (GET /api/v1/health).
	 *
	 * @param Request $request Incoming HTTP request (unused).
	 * @return array<string, mixed> JSON-ready success response.
	 * @since 1.0.0
	 */
	public function health( Request $request ): array {
		unset( $request );

		return JsonResponse::success(
			array(
				'status'   => 'ok',
				'database' => 'connected',
			),
			'PeakURL PHP app is running.',
		);
	}

	/**
	 * Write the HTTP response (status, headers, cookies, and body).
	 *
	 * @param array<string, mixed> $response Structured response from a handler.
	 * @param Request              $request  The originating request (for cookies).
	 * @return void
	 * @since 1.0.0
	 */
	private function send_response( array $response, Request $request ): void {
		$status  = isset( $response['status'] ) ? (int) $response['status'] : 200;
		$headers = isset( $response['headers'] ) ? $response['headers'] : array();
		$body    = $response['body'] ?? null;

		foreach ( $headers as $name => $value ) {
			header( $name . ': ' . $value, true, $status );
		}

		http_response_code( $status );

		foreach ( $request->get_response_cookies() as $cookie_header ) {
			header( 'Set-Cookie: ' . $cookie_header, false );
		}

		if ( 'HEAD' === $request->get_method() ) {
			return;
		}

		if ( is_array( $body ) || is_object( $body ) ) {
			if ( ! isset( $headers['Content-Type'] ) ) {
				header( 'Content-Type: application/json; charset=utf-8' );
			}

			try {
				echo json_encode(
					$body,
					JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR,
				);
			} catch ( \JsonException $exception ) {
				if ( ! empty( $this->config[ Constants::DEBUG ] ) ) {
					error_log( (string) $exception );
				}

				http_response_code( 500 );
				header( 'Content-Type: application/json; charset=utf-8' );
				echo '{"success":false,"message":"JSON encoding failed.","data":[],"timestamp":"' .
					gmdate( DATE_ATOM ) .
					'"}';
			}
			return;
		}

		echo (string) $body;
	}
}
