<?php
/**
 * Download
 *
 * @package     SugarCommerce\Exports
 * @copyright   Copyright (c) 2026, ArrayPress Limited
 * @license     GPL2+
 * @since       1.0.0
 */

declare( strict_types=1 );

namespace SugarCommerce\Exports;

use SugarCommerce\Exports\Utils\Runtime;
use SugarCommerce\Storage\Files\ContentDisposition;
use WP_Error;

/**
 * Handing over a finished export.
 *
 * Through admin-post.php rather than the REST API, because the link is
 * opened from an email as often as from the page. A REST request carries
 * the person's session only with a nonce, which an email cannot have, so
 * it would arrive signed out; admin-post.php reads the session cookie as
 * any admin page does, and a person who is not signed in is sent to sign
 * in and brought back.
 *
 * The link is signed, and the signature covers the run, the export, the
 * person it was made for and when it stops working -- a day at most -- so
 * it cannot be moved to another run, handed to a colleague, or made to
 * last longer. Then everything the signature promised is checked again
 * anyway: that the person is signed in, that the run is theirs, that they
 * still have the export's capability, and that the file is inside the
 * guarded folder.
 *
 * The file is read off disk and streamed, and deleted once it has been sent
 * in full: a link works once. It is never at a URL anybody knows -- the
 * link carries the run's token, and the file has a random name of its own.
 *
 * @since 1.0.0
 */
final class Download {

	/**
	 * Listen for the link.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public static function boot(): void {
		add_action( 'admin_post_' . self::action(), [ __CLASS__, 'serve' ] );
		add_action( 'admin_post_nopriv_' . self::action(), [ __CLASS__, 'sign_in' ] );
	}

	/**
	 * The admin-post action the link names.
	 *
	 * @since 1.0.0
	 *
	 * @return string
	 */
	public static function action(): string {
		return Runtime::key( 'download' );
	}

	/**
	 * The link to a finished export, for the person who started it.
	 *
	 * @since 1.0.0
	 *
	 * @param Run $run The run.
	 *
	 * @return string
	 */
	public static function url( Run $run ): string {
		return add_query_arg(
			[
				'action'    => self::action(),
				'export'    => $run->export(),
				'run'       => $run->token(),
				'expires'   => $run->expires(),
				'signature' => self::sign( $run->token(), $run->export(), $run->user(), $run->expires() ),
			],
			admin_url( 'admin-post.php' )
		);
	}

	/**
	 * The signature a link carries.
	 *
	 * An HMAC with the site's auth salt, from wp-config.php: nothing in the
	 * database alone is enough to make one.
	 *
	 * @since 1.0.0
	 *
	 * @param string $token   The run.
	 * @param string $export  The export.
	 * @param int    $user    Who it is for.
	 * @param int    $expires When it stops working.
	 *
	 * @return string
	 */
	public static function sign( string $token, string $export, int $user, int $expires ): string {
		return hash_hmac( 'sha256', implode( '|', [ Runtime::key(), $token, $export, $user, $expires ] ), wp_salt( 'auth' ) );
	}

	/**
	 * Whether a link may be followed, by the person following it.
	 *
	 * @since 1.0.0
	 *
	 * @param array<string, mixed> $query The link's query arguments.
	 * @param int|null             $now   The moment to judge it by. Now,
	 *                                    unless a test says.
	 *
	 * @return array{0: Run, 1: Export}|WP_Error The run and its export, or
	 *                                           why not, with a status.
	 */
	public static function check( array $query, ?int $now = null ): array|WP_Error {
		$now       = $now ?? time();
		$user      = get_current_user_id();
		$token     = sanitize_key( (string) ( $query['run'] ?? '' ) );
		$id        = sanitize_key( (string) ( $query['export'] ?? '' ) );
		$expires   = (int) ( $query['expires'] ?? 0 );
		$signature = (string) ( $query['signature'] ?? '' );

		if ( $user < 1 ) {
			return new WP_Error( 'export_signed_out', __( 'Sign in to download this export.', 'sugarcommerce' ), [ 'status' => 401 ] );
		}

		// Signed for the person following it: a link forwarded to anyone
		// else fails here, before anything is looked up.
		if ( '' === $signature || ! hash_equals( self::sign( $token, $id, $user, $expires ), $signature ) ) {
			return new WP_Error( 'export_not_yours', __( 'This download link is not yours, or has been changed.', 'sugarcommerce' ), [ 'status' => 403 ] );
		}

		if ( $expires < $now ) {
			return new WP_Error( 'export_expired', __( 'This download link has expired. Export the file again to get a new one.', 'sugarcommerce' ), [ 'status' => 410 ] );
		}

		$run = Run::find( $token );

		if ( null === $run || ! $run->is_ready() || $run->export() !== $id ) {
			return new WP_Error( 'export_gone', __( 'This export is no longer here. Export the file again to get a new one.', 'sugarcommerce' ), [ 'status' => 404 ] );
		}

		if ( ! $run->belongs_to( $user ) ) {
			return new WP_Error( 'export_not_yours', __( 'This download link is not yours, or has been changed.', 'sugarcommerce' ), [ 'status' => 403 ] );
		}

		$export = Exports::get( $id );

		if ( null === $export ) {
			return new WP_Error( 'export_gone', __( 'This export is no longer here. Export the file again to get a new one.', 'sugarcommerce' ), [ 'status' => 404 ] );
		}

		// Asked again now, not when the link was made: a role taken away
		// since takes the file away with it.
		if ( ! $export->is_permitted() ) {
			return new WP_Error( 'export_forbidden', __( 'You are not allowed to download this export.', 'sugarcommerce' ), [ 'status' => 403 ] );
		}

		if ( null === Files::inside( $run->file() ) ) {
			return new WP_Error( 'export_gone', __( 'This export is no longer here. Export the file again to get a new one.', 'sugarcommerce' ), [ 'status' => 404 ] );
		}

		return [ $run, $export ];
	}

	/**
	 * Follow a link: check it, record it, send the file.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public static function serve(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- the link is signed for its run, export, person and expiry, and checked by check(); a nonce would stop it working from an email.
		$checked = self::check( wp_unslash( $_GET ) );

		if ( $checked instanceof WP_Error ) {
			$data = (array) $checked->get_error_data();

			wp_die(
				esc_html( $checked->get_error_message() ),
				esc_html__( 'Download', 'sugarcommerce' ),
				[
					'response'  => (int) ( $data['status'] ?? 403 ),
					'back_link' => true,
				]
			);
		}

		[ $run, $export ] = $checked;

		// What anything else has printed, or is holding output back for: a
		// stray byte would be the first of the file, whose last would be cut
		// off by its length, and a buffer would hold all of it in memory.
		while ( ob_get_level() > 0 && ob_end_clean() ) {
			continue;
		}

		self::deliver( $run, $export );

		exit;
	}

	/**
	 * Record the download and send the file.
	 *
	 * Once it has gone out in full it is deleted, with what was known about
	 * it, whoever wrote it: the browser or the background. A download cut
	 * off part way leaves it for another try, until its link expires.
	 *
	 * @since 1.0.0
	 *
	 * @param Run    $run    The run.
	 * @param Export $export Its export.
	 *
	 * @return void
	 */
	public static function deliver( Run $run, Export $export ): void {
		// Asked about, not downloaded: a HEAD request is sent the headers and
		// nothing else, and the link still works once after it.
		if ( self::is_head() ) {
			self::send( $run );

			return;
		}

		/**
		 * Fires as a finished export is downloaded, before it is sent.
		 *
		 * @since 1.0.0
		 *
		 * @param array<string, mixed> $run    What is known about it. See Run::describe().
		 * @param Export               $export The export.
		 */
		do_action( Runtime::hook( 'downloaded' ), $run->describe(), $export );

		if ( self::send( $run ) ) {
			$run->delete();
		}
	}

	/**
	 * The headers the file is sent with.
	 *
	 * Never kept by a browser or a proxy, always saved rather than shown,
	 * and never read as anything but a CSV.
	 *
	 * @since 1.0.0
	 *
	 * @param Run $run  The run.
	 * @param int $size How many bytes it is.
	 *
	 * @return array<string, string> Header => value.
	 */
	public static function headers( Run $run, int $size ): array {
		return [
			'Cache-Control'          => 'no-store, no-cache, must-revalidate, max-age=0, private',
			'Pragma'                 => 'no-cache',
			'Content-Type'           => 'text/csv; charset=utf-8',
			'Content-Disposition'    => ContentDisposition::attachment( $run->filename() ),
			'Content-Length'         => (string) $size,
			'X-Content-Type-Options' => 'nosniff',
		];
	}

	/**
	 * Stream the file.
	 *
	 * @since 1.0.0
	 *
	 * @param Run $run The run.
	 *
	 * @return bool Whether all of it went out.
	 */
	public static function send( Run $run ): bool {
		$path = Files::inside( $run->file() );

		if ( null === $path ) {
			return false;
		}

		$size = (int) filesize( $path );

		if ( ! headers_sent() ) {
			// Core's no-cache headers first, then this file's own, which
			// replace any of the same name.
			nocache_headers();

			foreach ( self::headers( $run, $size ) as $name => $value ) {
				header( $name . ': ' . $value );
			}
		}

		if ( self::is_head() ) {
			return false;
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_readfile -- streamed as it is read; WP_Filesystem would hold the whole export in memory first. Checked to be inside the guarded folder.
		$sent = readfile( $path );

		return $size === $sent && 0 === connection_aborted();
	}

	/**
	 * Whether only the headers were asked for.
	 *
	 * PHP throws the body of such an answer away, but readfile() still says
	 * all of it was sent.
	 *
	 * @since 1.0.0
	 *
	 * @return bool
	 */
	private static function is_head(): bool {
		return 'HEAD' === strtoupper( sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ?? '' ) ) );
	}

	/**
	 * Somebody signed out followed a link: sign in, and come back to it.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public static function sign_in(): void {
		auth_redirect();
	}
}
