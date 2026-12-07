<?php
/**
 * Controller
 *
 * @package     SugarCommerce\Exports
 * @copyright   Copyright (c) 2026, ArrayPress Limited
 * @license     GPL2+
 * @since       1.0.0
 */

declare( strict_types=1 );

namespace SugarCommerce\Exports\Rest;

use SugarCommerce\Exports\Export;
use SugarCommerce\Exports\Exports;
use SugarCommerce\Exports\Run;
use SugarCommerce\Exports\Runner;
use SugarCommerce\Exports\Utils\Runtime;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

/**
 * The endpoints the export controls talk to: start, the next batch, cancel,
 * and how a background run is getting on.
 *
 * Every one of them asks the export's capability, on every request. A run
 * started by somebody allowed to start it is not a licence for anyone else
 * to keep pulling rows out of it, so every request about a run is also
 * checked against the person who started it -- and one that is not theirs
 * is answered as if it did not exist.
 *
 * The namespace comes from Runtime rather than being written here: two
 * plugins each bundling a prefixed copy would otherwise register the same
 * routes, and core would dispatch one plugin's exports to the other's
 * registry.
 *
 * @since 1.0.0
 */
final class Controller {

	/**
	 * Whether the routes are attached.
	 *
	 * @var bool
	 */
	private static bool $booted = false;

	/**
	 * Attach the routes, once.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public static function boot(): void {
		if ( self::$booted ) {
			return;
		}

		self::$booted = true;

		add_action( 'rest_api_init', [ __CLASS__, 'register' ] );
	}

	/**
	 * Register them.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public static function register(): void {
		$namespace = Runtime::rest_namespace();

		$token = [
			'required'          => true,
			'type'              => 'string',
			'validate_callback' => static fn( $value ): bool => 1 === preg_match( Run::TOKEN, (string) $value ),
		];

		register_rest_route(
			$namespace,
			'/start',
			[
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => [ __CLASS__, 'start' ],
				'permission_callback' => [ __CLASS__, 'may_start' ],
				'args'                => [
					'export'     => [
						'required'          => true,
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_key',
					],
					'args'       => [
						'type'              => 'object',
						'default'           => [],
						// Core hands a sanitizer the request and the name
						// as well, and clean()'s second parameter is how far
						// down it is.
						'sanitize_callback' => static fn( $value ): array => self::clean( $value ),
					],
					'background' => [
						'type'    => 'boolean',
						'default' => false,
					],
				],
			]
		);

		foreach ( [ 'batch', 'cancel' ] as $route ) {
			register_rest_route(
				$namespace,
				'/' . $route,
				[
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => [ __CLASS__, $route ],
					'permission_callback' => [ __CLASS__, 'may_continue' ],
					'args'                => [ 'token' => $token ],
				]
			);
		}

		register_rest_route(
			$namespace,
			'/status',
			[
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => [ __CLASS__, 'status' ],
				'permission_callback' => [ __CLASS__, 'may_continue' ],
				'args'                => [ 'token' => $token ],
			]
		);
	}

	/**
	 * Whether this person may start the export the request names.
	 *
	 * @since 1.0.0
	 *
	 * @param WP_REST_Request $request The request.
	 *
	 * @return true|WP_Error
	 */
	public static function may_start( WP_REST_Request $request ): bool|WP_Error {
		$export = Exports::get( (string) $request->get_param( 'export' ) );

		if ( null === $export ) {
			return new WP_Error( 'export_unknown', __( 'There is no export by that name.', 'sugarcommerce' ), [ 'status' => 404 ] );
		}

		return $export->is_permitted() ? true : self::forbidden();
	}

	/**
	 * Whether this person may carry on, cancel or look at the run the
	 * request names: theirs, and of an export they still may have.
	 *
	 * @since 1.0.0
	 *
	 * @param WP_REST_Request $request The request.
	 *
	 * @return true|WP_Error
	 */
	public static function may_continue( WP_REST_Request $request ): bool|WP_Error {
		$run = Run::find( (string) $request->get_param( 'token' ) );

		// Somebody else's run is answered exactly as no run: a token from a
		// log is not a way to learn that an export exists.
		if ( null === $run || ! $run->belongs_to( get_current_user_id() ) ) {
			return self::gone();
		}

		$export = Exports::get( $run->export() );

		if ( null === $export ) {
			return self::gone();
		}

		return $export->is_permitted() ? true : self::forbidden();
	}

	/**
	 * Start an export.
	 *
	 * @since 1.0.0
	 *
	 * @param WP_REST_Request $request The request.
	 *
	 * @return WP_REST_Response|WP_Error
	 */
	public static function start( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$export = Exports::get( (string) $request->get_param( 'export' ) );

		if ( ! $export instanceof Export ) {
			return self::gone();
		}

		$run = Runner::start(
			$export,
			self::clean( $request->get_param( 'args' ) ),
			(bool) $request->get_param( 'background' ),
			get_current_user_id()
		);

		if ( $run instanceof WP_Error ) {
			return $run;
		}

		return rest_ensure_response( $run->describe() );
	}

	/**
	 * Write the next batch of an export the browser is writing.
	 *
	 * @since 1.0.0
	 *
	 * @param WP_REST_Request $request The request.
	 *
	 * @return WP_REST_Response|WP_Error
	 */
	public static function batch( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		[ $run, $export ] = self::run( $request );

		// The background writes its own; a browser asking for a batch of
		// one is told where it has got to instead.
		if ( $run->is_background() ) {
			return rest_ensure_response( $run->describe() );
		}

		$moved = Runner::batch( $run, $export );

		if ( $moved instanceof WP_Error ) {
			return $moved;
		}

		return rest_ensure_response( $moved->describe() );
	}

	/**
	 * Cancel an export and delete what it wrote.
	 *
	 * Also what the page sends with navigator.sendBeacon() as somebody
	 * leaves it while the browser is still writing: the beacon cannot set a
	 * header, so it carries the REST nonce as `_wpnonce` in the address,
	 * which core reads the same way.
	 *
	 * @since 1.0.0
	 *
	 * @param WP_REST_Request $request The request.
	 *
	 * @return WP_REST_Response
	 */
	public static function cancel( WP_REST_Request $request ): WP_REST_Response {
		[ $run, $export ] = self::run( $request );

		Runner::cancel( $run, $export );

		return rest_ensure_response( [ 'cancelled' => true ] );
	}

	/**
	 * How a run is getting on.
	 *
	 * @since 1.0.0
	 *
	 * @param WP_REST_Request $request The request.
	 *
	 * @return WP_REST_Response
	 */
	public static function status( WP_REST_Request $request ): WP_REST_Response {
		[ $run ] = self::run( $request );

		return rest_ensure_response( $run->describe() );
	}

	/**
	 * What the page sent, reduced to plain values.
	 *
	 * Strings, numbers and lists of them, under keys that are keys, to two
	 * levels -- `filters[status]` is as deep as a form goes. What comes back
	 * is handed to the export's own callbacks and kept with the run for every
	 * later batch, so a request body is never stored and replayed as it
	 * came.
	 *
	 * @since 1.0.0
	 *
	 * @param mixed $value What arrived.
	 * @param int   $depth How far down this is.
	 *
	 * @return array<array-key, mixed>
	 */
	public static function clean( mixed $value, int $depth = 0 ): array {
		if ( ! is_array( $value ) ) {
			return [];
		}

		$clean = [];

		foreach ( $value as $key => $item ) {
			$key = is_int( $key ) ? $key : sanitize_key( (string) $key );

			if ( '' === $key ) {
				continue;
			}

			if ( is_array( $item ) ) {
				if ( $depth < 2 ) {
					$clean[ $key ] = self::clean( $item, $depth + 1 );
				}

				continue;
			}

			if ( is_bool( $item ) ) {
				$clean[ $key ] = $item;
			} elseif ( is_scalar( $item ) ) {
				$clean[ $key ] = sanitize_text_field( (string) $item );
			}
		}

		return $clean;
	}

	/**
	 * The run a request names, and its export. Only called once the
	 * permission callback has found both.
	 *
	 * @param WP_REST_Request $request The request.
	 *
	 * @return array{0: Run, 1: Export}
	 * @since 1.0.0
	 */
	private static function run( WP_REST_Request $request ): array {
		$run = Run::find( (string) $request->get_param( 'token' ) );

		return [ $run, Exports::get( $run->export() ) ];
	}

	/**
	 * The answer for a run or export that is not there, or not theirs.
	 *
	 * @return WP_Error
	 * @since 1.0.0
	 */
	private static function gone(): WP_Error {
		return new WP_Error( 'export_gone', __( 'This export is no longer running. It may have finished, been cancelled or been cleared away.', 'sugarcommerce' ), [ 'status' => 404 ] );
	}

	/**
	 * The answer for somebody without the capability.
	 *
	 * @return WP_Error
	 * @since 1.0.0
	 */
	private static function forbidden(): WP_Error {
		return new WP_Error( 'rest_forbidden', __( 'You are not allowed to export this.', 'sugarcommerce' ), [ 'status' => rest_authorization_required_code() ] );
	}
}
