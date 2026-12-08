<?php
/**
 * Controls
 *
 * @package     SugarCommerce\Exports
 * @copyright   Copyright (c) 2026, ArrayPress Limited
 * @license     GPL2+
 * @since       1.0.0
 */

declare( strict_types=1 );

namespace SugarCommerce\Exports;

use SugarCommerce\Exports\Utils\Runtime;
use SugarCommerce\Plugin\Assets;

/**
 * The part of an export's card that does the exporting: the button, the
 * bar, Cancel, the choice of the background and the link once it is ready.
 *
 * The card around it is the caller's -- a report's export card has its
 * title, its description and its filters -- and this goes inside it.
 * Whatever the script should send with the start, the caller adds when the
 * script asks: it fires `sugarcommerce-exports:collect` on the controls,
 * bubbling, with `detail.args` to add to, just before it starts. A card
 * whose own button starts the export -- one beside a screen's heading --
 * draws the controls with no button (`'button' => false`) and fires
 * `sugarcommerce-exports:start` on them; while one is running, that does
 * nothing.
 *
 * A button somewhere else -- beside a screen's heading -- that opens a
 * panel holding the controls and starts the export is trigger() and
 * panel(): the panel is hidden until the button is pressed, or while an
 * export started earlier is still being written, and hands the export the
 * filters it was drawn with.
 *
 *     echo Controls::trigger( 'orders', [ 'class' => 'page-title-action' ] );
 *     echo Controls::panel( 'orders', [ 'title' => __( 'Exporting the orders listed.', 'my-plugin' ), 'filters' => $listed ] );
 *
 * Everything the script needs is on the element itself -- the export, this
 * build's REST address and a nonce, and the person's background run if
 * they have one -- rather than in a global, so two copies of the library
 * on one page, under two prefixes, never read each other's.
 *
 * @since 1.0.0
 */
final class Controls {

	/**
	 * Load the script and the styles.
	 *
	 * On `admin_enqueue_scripts` for the screen the controls are drawn on,
	 * so the styles are in the head; the script goes in the footer.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public static function enqueue(): void {
		Assets::enqueue_style( Runtime::handle(), __FILE__, 'css/exports.css' );

		// Built from assets/js into assets/build. Its manifest names what
		// it imports -- wp-api-fetch, which renews a nonce that ran out
		// while the page was open, and wp-i18n for its words.
		Assets::enqueue_built_script( Runtime::handle(), __FILE__, 'exports' );
	}

	/**
	 * Draw the controls for an export.
	 *
	 * @since 1.0.0
	 *
	 * @param string               $id      The export.
	 * @param array<string, mixed> $options {
	 *     @type string|false $button What the button says. "Export CSV".
	 *                                False for none: the caller starts the
	 *                                export from a button of its own, by
	 *                                firing `sugarcommerce-exports:start` on
	 *                                the controls, and the row of buttons
	 *                                is there only while Cancel is.
	 * }
	 *
	 * @return void
	 */
	public static function render( string $id, array $options = [] ): void {
		echo self::html( $id, $options ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- every part escaped as it is built.
	}

	/**
	 * The controls, as markup.
	 *
	 * @since 1.0.0
	 *
	 * @param string               $id      The export.
	 * @param array<string, mixed> $options See render().
	 *
	 * @return string '' for an export that is not registered, or that this
	 *                person may not have.
	 */
	public static function html( string $id, array $options = [] ): string {
		$export = Exports::get( $id );

		if ( null === $export || ! $export->is_permitted() ) {
			return '';
		}

		$background = Exports::background( $export );
		$run        = $background ? Runner::current( $export, get_current_user_id() ) : null;
		$button     = $options['button'] ?? __( 'Export CSV', 'sugarcommerce' );

		$attributes = [
			'class'                      => 'sugarcommerce-exports',
			'data-sugarcommerce-exports' => $export->id(),
			'data-rest'                  => esc_url_raw( rest_url( Runtime::rest_namespace() . '/' ) ),
			'data-nonce'                 => wp_create_nonce( 'wp_rest' ),
			'data-background'            => $background ? '1' : '0',
			'data-run'                   => null === $run ? '' : (string) wp_json_encode( $run->describe() ),
		];

		$html = '<div';

		foreach ( $attributes as $name => $value ) {
			$html .= sprintf( ' %s="%s"', $name, esc_attr( $value ) );
		}

		$html .= '>';

		$html .= '<div class="sugarcommerce-exports-progress" hidden>'
			. '<div class="sugarcommerce-exports-bar" role="progressbar" aria-valuemin="0" aria-valuemax="100" aria-valuenow="0"><div class="sugarcommerce-exports-fill"></div></div>'
			. '<div class="sugarcommerce-exports-info">'
			. '<span class="sugarcommerce-exports-label" aria-live="polite"></span>'
			. '<span class="sugarcommerce-exports-percent"></span>'
			. '</div>'
			. '<p class="sugarcommerce-exports-note" hidden>' . esc_html( self::note( $export ) ) . '</p>'
			. '</div>';

		$html .= '<div class="sugarcommerce-exports-ready" hidden>'
			. '<p class="sugarcommerce-exports-ready-text">'
			. '<span class="sugarcommerce-exports-summary"></span> '
			. '<a class="sugarcommerce-exports-download" href="">' . esc_html__( 'Download', 'sugarcommerce' ) . '</a>'
			. '</p>'
			. '<p class="sugarcommerce-exports-until"></p>'
			. '</div>';

		$html .= '<p class="sugarcommerce-exports-error" role="alert" hidden></p>';

		if ( $background && self::choice( $export ) ) {
			$html .= '<label class="sugarcommerce-exports-background">'
				. '<input type="checkbox" class="sugarcommerce-exports-background-input"> '
				. esc_html( self::label( $export ) )
				. '</label>';
		}

		$html .= '<div class="sugarcommerce-exports-actions">'
			. ( false === $button ? '' : '<button type="button" class="button button-primary sugarcommerce-exports-start" data-text="' . esc_attr( (string) $button ) . '">'
				. '<span class="button-text">' . esc_html( (string) $button ) . '</span>'
				. '</button>' )
			. '<button type="button" class="button sugarcommerce-exports-cancel" hidden>' . esc_html__( 'Cancel', 'sugarcommerce' ) . '</button>'
			. '</div>';

		return $html . '</div>';
	}

	/**
	 * A button that opens an export's panel and starts it.
	 *
	 * Markup a list table's heading keeps through kses: a button with its
	 * class and the panel it controls, and nothing else.
	 *
	 * @since 1.0.0
	 *
	 * @param string               $id   The export.
	 * @param array<string, mixed> $args {
	 *     @type string $label What it says. "Export CSV".
	 *     @type string $class Its classes. "button".
	 *     @type string $panel The panel's id. panel_id().
	 * }
	 *
	 * @return string
	 */
	public static function trigger( string $id, array $args = [] ): string {
		return sprintf(
			'<button type="button" class="%1$s sugarcommerce-exports-trigger" aria-controls="%2$s">%3$s</button>',
			esc_attr( (string) ( $args['class'] ?? 'button' ) ),
			esc_attr( (string) ( $args['panel'] ?? self::panel_id( $id ) ) ),
			esc_html( (string) ( $args['label'] ?? __( 'Export CSV', 'sugarcommerce' ) ) )
		);
	}

	/**
	 * The panel a trigger() opens: a line saying what is exported, the
	 * controls with no button of their own, and the filters to start with.
	 *
	 * @since 1.0.0
	 *
	 * @param string               $id   The export.
	 * @param array<string, mixed> $args {
	 *     @type string                $id      Its id. panel_id().
	 *     @type string                $title   What it says over the controls.
	 *     @type array<string, scalar> $filters Sent as the export's `filters`.
	 * }
	 *
	 * @return string '' when there are no controls for this person.
	 */
	public static function panel( string $id, array $args = [] ): string {
		$controls = self::html( $id, [ 'button' => false ] );

		if ( '' === $controls ) {
			return '';
		}

		$title = (string) ( $args['title'] ?? '' );

		return sprintf(
			'<div id="%1$s" class="sugarcommerce-exports-panel" data-filters="%2$s" hidden>%3$s%4$s</div>',
			esc_attr( (string) ( $args['id'] ?? self::panel_id( $id ) ) ),
			esc_attr( (string) wp_json_encode( (object) array_filter( (array) ( $args['filters'] ?? [] ), 'is_scalar' ) ) ),
			'' !== $title ? '<p class="sugarcommerce-exports-panel-title">' . esc_html( $title ) . '</p>' : '',
			$controls
		);
	}

	/**
	 * An export's panel's id, unless one is given.
	 *
	 * @since 1.0.0
	 *
	 * @param string $id The export.
	 *
	 * @return string
	 */
	public static function panel_id( string $id ): string {
		return 'sugarcommerce-exports-panel-' . preg_replace( '/[^A-Za-z0-9_-]/', '', $id );
	}

	/**
	 * Whether the person is offered the choice of the background.
	 *
	 * Offered unless the plugin says otherwise. A plugin that decides for
	 * itself -- by the count, against the threshold -- says no here, and
	 * nobody is asked a question the site can answer.
	 *
	 * @param Export $export The export.
	 *
	 * @return bool
	 * @since 1.0.0
	 */
	private static function choice( Export $export ): bool {
		/**
		 * Filters whether the controls offer the choice of writing an
		 * export in the background. Without it, an export goes there only
		 * when it has more rows than the threshold.
		 *
		 * @since 1.0.0
		 *
		 * @param bool   $choice Whether to offer it. True.
		 * @param string $export The export's identifier.
		 */
		return (bool) apply_filters( Runtime::hook( 'background_choice' ), true, $export->id() );
	}

	/**
	 * What the choice of the background says.
	 *
	 * @param Export $export The export.
	 *
	 * @return string
	 * @since 1.0.0
	 */
	private static function label( Export $export ): string {
		/**
		 * Filters what the choice of writing an export in the background
		 * says: "Email me when it’s ready" for a plugin that sends one on
		 * `sugarcommerce_exports_ready`.
		 *
		 * @since 1.0.0
		 *
		 * @param string $label  The words.
		 * @param string $export The export's identifier.
		 */
		return (string) apply_filters( Runtime::hook( 'background_label' ), __( 'Finish it in the background', 'sugarcommerce' ), $export->id() );
	}

	/**
	 * What is said under the bar of an export written in the background.
	 *
	 * @param Export $export The export.
	 *
	 * @return string
	 * @since 1.0.0
	 */
	private static function note( Export $export ): string {
		/**
		 * Filters what is said under the bar while an export is written in
		 * the background.
		 *
		 * @since 1.0.0
		 *
		 * Asked again for each run in the background (Run::describe()'s
		 * `note`), with what is known about it, so the words can say how
		 * big it is and where the link will go; here, before any run, with
		 * nothing.
		 *
		 * @param string               $note   The words.
		 * @param string               $export The export's identifier.
		 * @param array<string, mixed> $run    The run's `title`, `total`
		 *                                     and `user`; empty before one.
		 */
		return (string) apply_filters( Runtime::hook( 'background_note' ), __( 'This carries on if you close the page.', 'sugarcommerce' ), $export->id(), [] );
	}
}
