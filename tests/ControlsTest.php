<?php
/**
 * The controls' markup.
 *
 * @package SugarCommerce\Exports
 */

declare( strict_types=1 );

namespace SugarCommerce\Exports\Tests;

use SugarCommerce\Exports\Controls;

/**
 * Everything the script needs is on the element; the choice of the
 * background is there only when there is a background.
 */
final class ControlsTest extends TestCase {

	/**
	 * The export, this build's REST address and a nonce, a button, a hidden
	 * bar and a hidden Cancel.
	 */
	public function test_the_controls_carry_what_the_script_needs(): void {
		$this->numbers( 5 );

		$html = Controls::html( 'numbers', [ 'button' => 'Export <CSV>' ] );

		$this->assertStringContainsString( 'data-sugarcommerce-exports="numbers"', $html );
		$this->assertStringContainsString( 'data-rest="https://example.test/wp-json/sugarcommerce-exports/v1/"', $html );
		$this->assertStringContainsString( 'data-nonce="nonce"', $html );
		$this->assertStringContainsString( 'data-background="0"', $html );
		$this->assertStringContainsString( 'Export &lt;CSV&gt;', $html );
		$this->assertStringContainsString( 'class="button sugarcommerce-exports-cancel" hidden', $html );
		$this->assertStringContainsString( 'class="sugarcommerce-exports-progress" hidden', $html );
		$this->assertStringNotContainsString( 'sugarcommerce-exports-background-input', $html, 'No background, no choice of it.' );
	}

	/**
	 * Controls a card starts from a button of its own have none, and keep
	 * Cancel; the stylesheet gives their row no room until Cancel shows.
	 */
	public function test_controls_with_no_button_of_their_own(): void {
		$this->numbers( 5 );

		$html = Controls::html( 'numbers', [ 'button' => false ] );

		$this->assertStringNotContainsString( 'sugarcommerce-exports-start', $html );
		$this->assertStringContainsString( '<div class="sugarcommerce-exports-actions"><button type="button" class="button sugarcommerce-exports-cancel" hidden>', $html );

		$css = (string) file_get_contents( dirname( __DIR__ ) . '/assets/css/exports.css' );

		$this->assertMatchesRegularExpression( '/\.sugarcommerce-exports-actions:not\(:has\(> :not\(\[hidden\]\)\)\)\s*\{\s*display:\s*none;/', $css );
	}

	/**
	 * With a background, the choice, its words from the filter, and the
	 * person's running export carried in.
	 */
	public function test_with_a_background_the_choice_and_the_running_export(): void {
		$this->queue();

		add_filter( 'sugarcommerce_exports_background_label', static fn(): string => 'Email me when it’s ready' );

		$export = $this->numbers( 5 );
		$run    = $this->start( $export, true );
		$html   = Controls::html( 'numbers' );

		$this->assertStringContainsString( 'data-background="1"', $html );
		$this->assertStringContainsString( 'Email me when it’s ready', $html );
		$this->assertStringContainsString( esc_attr( '"token":"' . $run->token() . '"' ), $html );
	}

	/**
	 * A plugin that decides for itself offers no choice: the background is
	 * still there, for an export over the threshold.
	 */
	public function test_a_plugin_can_leave_the_choice_out(): void {
		$this->queue();
		$this->numbers( 5 );

		add_filter( 'sugarcommerce_exports_background_choice', static fn( bool $choice, string $export ): bool => 'numbers' !== $export, 10, 2 );

		$html = Controls::html( 'numbers' );

		$this->assertStringContainsString( 'data-background="1"', $html );
		$this->assertStringNotContainsString( 'sugarcommerce-exports-background-input', $html );
	}

	/**
	 * Nothing for somebody who may not have it, or an export nobody
	 * registered.
	 */
	public function test_nothing_for_somebody_who_may_not_export(): void {
		$this->numbers( 5 );

		$GLOBALS['ex_caps'] = [];

		$this->assertSame( '', Controls::html( 'numbers' ) );
		$this->assertSame( '', Controls::html( 'other' ) );
	}

	/**
	 * A button elsewhere opens a panel of controls with no button of their
	 * own, which carries the filters to start with; nothing for somebody
	 * who may not export.
	 */
	public function test_a_button_elsewhere_and_its_panel(): void {
		$this->numbers( 5 );

		$this->assertSame(
			'<button type="button" class="page-title-action sugarcommerce-exports-trigger" aria-controls="log-export">Export &lt;CSV&gt;</button>',
			Controls::trigger(
				'numbers',
				[
					'class' => 'page-title-action',
					'panel' => 'log-export',
					'label' => 'Export <CSV>',
				]
			)
		);
		$this->assertStringContainsString( 'class="button sugarcommerce-exports-trigger" aria-controls="sugarcommerce-exports-panel-numbers">Export CSV</button>', Controls::trigger( 'numbers' ) );

		$panel = Controls::panel(
			'numbers',
			[
				'id'      => 'log-export',
				'title'   => 'Exporting the entries listed.',
				'filters' => [
					'type' => 'login',
					'list' => [ 'not', 'scalar' ],
				],
			]
		);

		$this->assertStringStartsWith( '<div id="log-export" class="sugarcommerce-exports-panel" data-filters="{&quot;type&quot;:&quot;login&quot;}" hidden><p class="sugarcommerce-exports-panel-title">Exporting the entries listed.</p><div class="sugarcommerce-exports"', $panel );
		$this->assertStringNotContainsString( 'sugarcommerce-exports-start', $panel );
		$this->assertStringContainsString( 'data-filters="{}"', Controls::panel( 'numbers' ) );

		$GLOBALS['ex_caps'] = [];

		$this->assertSame( '', Controls::panel( 'numbers' ) );
	}
}
