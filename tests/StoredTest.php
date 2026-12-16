<?php
/**
 * Where a run's files are kept, and under what names.
 *
 * @package SugarCommerce\Exports
 */

declare( strict_types=1 );

namespace SugarCommerce\Exports\Tests;

use SugarCommerce\Exports\Files;
use SugarCommerce\Exports\Run;
use SugarCommerce\Exports\Utils\Runtime;
use SugarCommerce\Storage\Folders\Folders;

/**
 * The files have random names of their own, which only an option on the
 * site ties to a token, in a folder storage guards and knows about.
 */
final class StoredTest extends TestCase {

	/**
	 * The rows and the state are stored under a random name that has
	 * nothing to do with the token the page and the link use.
	 */
	public function test_the_files_are_named_at_random_not_by_token(): void {
		$export = $this->numbers( 5 );
		$run    = $this->finish( $this->start( $export ), $export );

		$this->assertMatchesRegularExpression( Run::NAME, $run->name() );
		$this->assertSame( $run->name() . '.csv', basename( $run->file() ) );
		$this->assertFileExists( Files::path( $run->name(), 'json' ) );

		$listing = implode( "\n", (array) scandir( Files::folder()->path() ) );

		$this->assertStringNotContainsString( $run->token(), $listing, 'No file in the folder is named by the token.' );
		$this->assertStringNotContainsString( substr( $run->token(), 0, 8 ), $listing );

		$other = $this->start( $export );

		$this->assertNotSame( $run->name(), $other->name(), 'Every run has a name of its own.' );
	}

	/**
	 * Only an option on the site, not autoloaded, says which files are a
	 * token's; a run is found through it.
	 */
	public function test_a_token_is_tied_to_its_files_by_an_option(): void {
		$run    = $this->start( $this->numbers( 5 ) );
		$option = Run::index( $run->token() );

		$this->assertSame( Runtime::key( 'run_' . $run->token() ), $option );
		$this->assertSame( $run->name(), $GLOBALS['ex_options'][ $option ] );
		$this->assertFalse( $GLOBALS['ex_autoload'][ $option ], 'Not loaded on every request.' );
		$this->assertSame( $run->name(), Run::find( $run->token() )?->name() );

		// Without the option, the token finds nothing, though the files
		// are still there.
		unset( $GLOBALS['ex_options'][ $option ] );

		$this->assertNull( Run::find( $run->token() ) );
	}

	/**
	 * An option whose files have gone is removed as it is found wanting.
	 */
	public function test_an_option_whose_files_have_gone_goes_too(): void {
		$run = $this->start( $this->numbers( 5 ) );

		unlink( Files::path( $run->name(), 'json' ) );

		$this->assertNull( Run::find( $run->token() ) );
		$this->assertArrayNotHasKey( Run::index( $run->token() ), $GLOBALS['ex_options'] );
	}

	/**
	 * A state file that is part way through being written is waited for, not
	 * read empty: the run would be taken for gone, and forgotten.
	 */
	public function test_a_state_file_being_written_is_waited_for(): void {
		$run   = $this->start( $this->numbers( 5 ) );
		$path  = Files::path( $run->name(), 'json' );
		$state = (string) file_get_contents( $path );

		// As save() does it, in another process, stopped half way.
		$code   = '$f = fopen( $argv[1], "cb" ); flock( $f, LOCK_EX ); ftruncate( $f, 0 ); echo "emptied"; usleep( 300000 ); fwrite( $f, $argv[2] );';
		$writer = proc_open( [ PHP_BINARY, '-n', '-r', $code, '--', $path, $state ], [ 1 => [ 'pipe', 'w' ] ], $pipes );

		$this->assertIsResource( $writer );
		$this->assertSame( 'emptied', fread( $pipes[1], 7 ) );

		$found = Run::find( $run->token() );

		proc_close( $writer );

		$this->assertSame( $run->name(), $found?->name() );
		$this->assertArrayHasKey( Run::index( $run->token() ), $GLOBALS['ex_options'] );
	}

	/**
	 * A state file that says it is another run's is not believed.
	 */
	public function test_a_state_file_is_checked_against_its_name(): void {
		$run   = $this->start( $this->numbers( 5 ) );
		$other = $this->start( $this->numbers( 5 ) );

		// The first token's option pointed at the second run's files.
		$GLOBALS['ex_options'][ Run::index( $run->token() ) ] = $other->name();

		$this->assertNull( Run::find( $run->token() ) );
		$this->assertNull( Run::read( '../' . $other->name() ) );
		$this->assertNull( Run::read( $run->token() ) );
	}

	/**
	 * The folder is registered with storage as soon as an export is, guarded
	 * on admin_init, and has its .htaccess and index files once written to.
	 */
	public function test_the_folder_is_registered_and_guarded(): void {
		$this->assertNull( Folders::get( Runtime::key() ) );

		$this->numbers( 5 );

		$folder = Folders::get( Runtime::key() );

		$this->assertNotNull( $folder, 'Registered as the first export is.' );
		$this->assertArrayHasKey( Runtime::key(), Folders::all() );
		$this->assertTrue( $folder->get( 'auto_protect' ) );
		$this->assertFalse( $folder->get( 'dated' ) );

		$this->start( $this->numbers( 5 ) );

		$this->assertFileExists( $folder->path() . '/.htaccess' );
		$this->assertFileExists( $folder->path() . '/index.php' );
		$this->assertStringContainsString( 'Require all denied', (string) file_get_contents( $folder->path() . '/.htaccess' ) );
	}

	/**
	 * Without being told, the folder is the build's own, directly under
	 * uploads: Login Activity's copy keeps
	 * `uploads/loginactivity_sugarcommerce_exports/`.
	 */
	public function test_the_folder_is_the_builds_own_by_default(): void {
		$this->assertSame( Runtime::key(), Files::folder()->relative() );
	}

	/**
	 * A plugin puts the folder under its own root, inside the folder that
	 * guards it: index files of its own, the root's .htaccess, and the
	 * files written there.
	 */
	public function test_a_plugin_says_where_the_folder_is(): void {
		Folders::register(
			'shop_private',
			[
				'path'  => 'shop/private',
				'dated' => false,
			]
		);

		$folder = Files::locate( 'shop/private/', 'exports', [ 'within' => 'shop_private' ] );

		$this->assertSame( 'shop/private/exports', $folder->relative() );
		$this->assertSame( $folder, Folders::get( Runtime::key() ), 'Registered where it now is.' );
		$this->assertSame( 'shop_private', $folder->parent()?->id() );
		$this->assertFalse( $folder->get( 'dated' ) );

		$run = $this->finish( $this->start( $this->numbers( 5 ) ), $this->numbers( 5 ) );

		$this->assertStringStartsWith( $folder->path() . '/', $run->file() );
		$this->assertFileExists( $run->file() );
		$this->assertFileExists( $folder->path() . '/index.php' );
		$this->assertFileDoesNotExist( $folder->path() . '/.htaccess', 'The root refuses for it.' );
		$this->assertFileExists( dirname( $folder->path() ) . '/.htaccess' );
	}
}
