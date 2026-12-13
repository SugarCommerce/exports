# SugarCommerce Exports

CSV exports that do not time out: written a batch at a time from the
browser, with a bar and a Cancel button, or in the background on Action
Scheduler when the file is too big to wait for -- and handed over through a
signed link that works once, for the person who asked, for a day at most.

## What it does

An export works until somebody has a year of orders. Then the one request
that builds the file runs out of time, or memory, and the person gets a
white page. Writing it a batch at a time, each batch its own request, fixes
that, and brings new problems: the page has to stay open, closing it leaves
half a customer list on disk, and half a million rows is a page held open
for minutes by somebody who did not know it had to be.

This is all of that, once. An export is a list of columns, something that
counts the rows and something that reads a batch of them. The library
writes the file -- from the browser while the person watches, or in the
background when there are too many rows or they ask -- deletes what nobody
finished, and hands the file over only to the person it was made for.

It sends no email. When an export is ready it says so on a hook, with the
link, and the plugin decides whether that is an email, a notice, or nothing.

## Features

* Write a CSV a batch at a time, reading the rows by offset or by key
* Cancel an export part way, and delete what it had written
* Warn before a page writing an export is left, and cancel it if it is left anyway
* Write a big export in the background on Action Scheduler, a chunk an action, resuming exactly where an action died
* Follow a background export's progress on the page, and close the page if you like
* Hand the file over through a signed link, for one person, once, within a day
* Delete a file once it has been downloaded; clear out files nobody finished after a day, and finished ones nobody downloaded when their link expires
* Defuse every cell a spreadsheet would run as a formula

## Installation

```bash
composer require sugarcommerce/exports
```

It requires `sugarcommerce/storage`, whose guarded upload folder the files are
written to, `sugarcommerce/text` for the CSV, and `sugarcommerce/plugin`. The
background needs `sugarcommerce/jobs` and a running copy of Action Scheduler;
without both, every export is written in the browser.

## Quick start

```php
use SugarCommerce\Exports\Controls;
use SugarCommerce\Exports\Exports;

add_action( 'init', function () {
	Exports::register( 'myshop-orders', [
		'title'      => __( 'Orders', 'my-shop' ),
		'capability' => 'manage_options',
		'columns'    => [ 'number' => __( 'Order', 'my-shop' ), 'total' => __( 'Total', 'my-shop' ) ],
		'count'      => fn( array $args ): int => myshop_count_orders( $args['filters'] ?? [] ),
		'rows'       => function ( array $args ): array {
			$rows = myshop_order_rows( $args['filters'] ?? [], $args['after'] ?? 0, $args['limit'] );

			return [ 'rows' => $rows, 'cursor' => [] === $rows ? null : end( $rows )['id'] ];
		},
	] );
} );

// On the screen, inside whatever card the export has:
Controls::render( 'myshop-orders' );

// And on admin_enqueue_scripts for that screen:
Controls::enqueue();
```

## Registering an export

| Key | What it is |
|---|---|
| `title` | What it is called. |
| `capability` | What it takes to start it, carry it on or download it. `manage_options`. |
| `columns` | Column key => heading, in order. A row's key with no heading is its own heading. |
| `count` | `( array $args ): int` -- how many rows. Asked once, as it starts. |
| `rows` | `( array $args ): array` -- one batch. `$args` has `offset`, `limit` and `after`. |
| `args` | `( array $given, Export $export ): array` -- what the rows are asked for with, from what the page sent. |
| `batch_size` | Rows a batch. 1,000. |
| `filename` | The file's name, or `( array $args ): string`. The day and `.csv` are added. |
| `background` | Whether it may be written in the background. True. |

**Rows by key.** A row source that answers `[ 'rows' => [...], 'cursor' =>
$last_id ]` is handed that cursor back as `after` on the next batch. Read by
offset, the hundredth batch counts its way past 99,000 rows first; read by
key, every batch costs the same. One that answers a plain list is paged by
`offset`, as before.

**What the page sends.** Just before it starts, the controls fire
`sugarcommerce-exports:collect` on themselves, bubbling, with `detail.args`
to add to. The card around them adds what it knows -- the reports library
adds the period and the card's filters. The server reduces what arrives to
strings and lists of them, two levels deep, and hands it to `args`, whose
answer is kept with the run: every later batch, including one an hour later
in the background, is asked with the same. So it must be plain values.

**Started from a button of the card's own.** Controls drawn with
`Controls::render( 'myshop-orders', [ 'button' => false ] )` have no start
button: the card's own -- one beside the screen's heading -- fires
`sugarcommerce-exports:start` on them (`[data-sugarcommerce-exports]`), and
they start as their button would have. While one is running, it does
nothing. Their row of buttons takes no room until Cancel is in it.

```js
document
	.querySelector( '[data-sugarcommerce-exports="myshop-orders"]' )
	.dispatchEvent( new CustomEvent( 'sugarcommerce-exports:start' ) );
```

**A button beside the heading, the controls in a panel.** The usual case of
the above is a list's Export button by its heading and the controls in a
panel under it, hidden until there is something to show. `trigger()` is the
button (markup a list table's heading keeps through kses) and `panel()` the
panel: the button shows it and starts the export -- or shows how far one
already being written has got -- and the panel hands the export its
`filters` as it starts (`args.filters`). A panel whose export is still being
written in the background, or is ready, shows as the page opens.

```php
echo Controls::trigger( 'myshop-orders', [ 'class' => 'page-title-action', 'label' => __( 'Export CSV', 'my-plugin' ) ] );

echo Controls::panel( 'myshop-orders', [
	'title'   => __( 'Exporting the orders listed.', 'my-plugin' ),
	'filters' => [ 'status' => 'paid' ],
] );
```

**A family registered late.** A screen that puts itself together only when
something asks -- a report -- names a callback that registers its exports
when one of them is first asked for:

```php
Exports::source( 'shop_reports-', fn() => Reports::get( 'shop_reports' )?->get_exports() );
```

## In the browser

Each batch is a request, the next sent when the last has answered. The line
under the bar is the server's -- "Exporting 120,000 / 508,738", with the
numbers written by `number_format_i18n()` -- and the script formats nothing.

While it runs, the page asks the browser to warn before it is left ("An
export is still running. If you leave, it stops."). Left anyway, the page
sends `navigator.sendBeacon()` to the cancel route, the one request a browser
sends from a page that is going; it carries the REST nonce as `_wpnonce` in
the address, since a beacon cannot set a header. The half-written file is
deleted at once. Cancel does the same from the button.

When the last batch is in, the page opens the signed link and the file
downloads. A file the browser wrote is the browser's to take once: it is
deleted as it is sent.

## In the background

Offered only when this build bundles `sugarcommerce/jobs` and Action
Scheduler is running (`Scheduler::available()`). Both, and not only the
second: the class is named through `Build::sibling()`, so a plugin that left
jobs out never finds another plugin's copy, and has no background on a site
where Action Scheduler happens to be loaded by somebody else.

An export goes to the background when it has more rows than the threshold
(`sugarcommerce_exports_threshold`, 100,000 unless filtered), or when the
person ticks the choice under the card (its words are
`sugarcommerce_exports_background_label`; "Email me when it’s ready" for a
plugin that sends one). A plugin that would rather decide for the person
leaves the choice out (`sugarcommerce_exports_background_choice`, false),
and then only the threshold sends one there. The page can be closed. While it is open it asks
every five seconds how far the export has got and shows it, with Cancel.
One background export a person an export: asked again while one runs, the
running one is handed back.

Each action writes up to 25,000 rows or 20 seconds' worth
(`sugarcommerce_exports_chunk_rows`, `_chunk_seconds`), or until the process
has used six tenths of its memory (`_chunk_full`; WordPress's runtime cache is
let go after every batch), then queues the next and stops. The run's state is saved after every whole batch with the file's
length then; the next batch cuts the file back to that length before it
writes, so an action killed part way through a batch -- a fatal error, a
host's time limit -- leaves no row in the file twice. Because a killed
action never gets to say it failed, each action first queues its own retry
ten minutes out, and takes it back once it has queued the next chunk. A
batch that fails cleanly is tried again after a minute, then five; on the
third failure the export is given up, its half-written file deleted, and
`sugarcommerce_exports_failed` fires. The actions go in the
`sugarcommerce_exports_group` group -- the plugin's own, so its uninstall
clears them.

## When it is ready

```php
add_action( 'sugarcommerce_exports_ready', function ( array $ready, Export $export ) {
	if ( 'background' !== $ready['mode'] ) {
		return; // The person was watching, and has the file.
	}

	$user = get_userdata( $ready['user'] );

	wp_mail(
		$user->user_email,
		sprintf( 'Your %s export is ready', $ready['title'] ),
		sprintf( "%s (%s).\n\nDownload: %s\n\n%s", $ready['title'], $ready['summary'], $ready['url'], $ready['until'] )
	);
}, 10, 2 );
```

`$ready` has `export`, `title`, `user`, `mode`, `notify` (whether they asked
to be told), `rows`, `bytes`, `summary` ("508,738 rows, 96 MB"), `file` (the
path on disk), `filename`, `url`, `expires` and `until` ("The link works
until 9 December 2026."), and `note`: for a run in the background, what the
page says under its bar -- `sugarcommerce_exports_background_note`, asked
with the export and the run's `title`, `total` and `user`, so it can say
"This one's big (48,213 orders), so we'll email it to you" -- and '' for one
the browser writes. The same shape, without `file`, goes to
`sugarcommerce_exports_started`, `_downloaded`, `_cancelled` and `_failed`,
for a plugin's audit trail.

## Downloads

Through `admin-post.php`, not REST: the link is opened from an email as
often as from the page, and a REST request carries the session only with a
nonce, which an email cannot have. A person who is signed out is sent to
sign in and brought back.

The link is an HMAC, with the site's auth salt, of the run, the export, the
person and when it stops working -- so it cannot be moved to another run,
forwarded, or made to last longer. Following it is checked again in full:
signed in, the link's own person, not expired, the run there and finished,
the export still registered and the person still holding its capability,
the file inside the guarded folder. The file is read off disk and streamed
with `Cache-Control: no-store`, as an attachment, with
`X-Content-Type-Options: nosniff`, and deleted once it has gone out in full:
a link works once.

Links work for a day (`sugarcommerce_exports_lifetime`, in seconds; it can
make that shorter, down to an hour, never longer).

## Files

The files are in a folder of their own under uploads (`{key}`, so
`uploads/sugarcommerce_exports/` unprefixed), registered with
`sugarcommerce/storage` as soon as an export is -- an .htaccess that refuses
everything, index files, and `Folders::server_rules()` for an nginx site --
so a plugin that checks `Folders::all()` checks it too.

A plugin that keeps its private files under one guarded root says where,
with a base path and the folder's name, and which registered folder covers
it; the files then go there, under that folder's .htaccess and nginx rule:

```php
Files::locate( 'shop/private', 'exports', [ 'within' => 'shop_private' ] ); // uploads/shop/private/exports/
```

A run's rows and what is known about it are `{name}.csv` and `{name}.json`,
where the name is 32 random letters and digits, made for the run and
unrelated to its token. The token is what the page and the link carry; only
an option on the site (`{key}_run_{token}`, not autoloaded) says which name
is whose. A link that leaks says nothing about where the file is, so a
server that ignores .htaccess still has nothing at a URL anybody knows. A
state file rather than a transient: a transient on a site with an object
cache can be evicted, and a background export half way through cannot be
forgotten because the cache was busy.

`Exports::shut_down()`, from the plugin's deactivation hook, removes every
file at once and takes the daily job off the schedule: with the plugin off
nothing would clear them later, and an export is a list of people. The
folder stays for the plugin being switched on again; a plugin being deleted
removes it.

A daily WP-Cron job removes a run nobody has written to for a day, a
finished one nobody downloaded once its link has expired, and a stray file
after a day.

## Two plugins, one library

Every runtime name -- the REST namespace, the hooks, the admin-post action,
the folder, the Action Scheduler hook and group -- comes from
`Utils\Runtime`, derived from the build's namespace. Two plugins each
bundling a Strauss-prefixed copy never answer each other's routes, read each
other's runs or share a folder. The controls carry their own REST address
and nonce, so two copies' script on one page each work their own.

## The script

| Module | Its job |
|---|---|
| `exports.js` | The entry: wires every set of controls once the page is ready |
| `exports/controls` | Start, the batches or the background, Cancel, the file |
| `exports/leave` | The warning before leaving, and the beacon if they leave anyway |
| `exports/poll` | A background run's progress, one question at a time |
| `exports/view` | What the controls show |
| `lib/rest` | Every request, through `@wordpress/api-fetch`; the beacon |

```bash
npm ci
npm run build      # assets/build, committed
npm run test:js    # Vitest, in jsdom (composer test:js runs it too)
npm run lint:js
```

## Security

* Every route asks the export's capability, on every request; a download
  asks it again when the link is followed.
* A run is its starter's. Another person's token is answered as no run at
  all, and a link signed for one person fails for anyone else.
* A row source's exception says only that the export could not be read; its
  message is shown under `WP_DEBUG` with `WP_DEBUG_DISPLAY`.
* Every cell goes through `SugarCommerce\Text\Csv`, which defuses a leading
  `=`, `+`, `-`, `@` or `|`.
* A file is read only when its path resolves inside the guarded folder.
* What the page sends is reduced to plain values before any callback sees
  it or it is kept.

## Source layout

* `src/Exports.php`: the registry, the threshold and the lifetime.
* `src/Export.php`: one export -- its columns, its callbacks, its capability.
* `src/Runner.php`: start, a batch, ready, cancel and fail -- one path for the
  browser and the background.
* `src/Run.php`: one export being written, and what is said about it.
* `src/Writer.php`, `src/Files.php`: the file, and the folder it is in.
* `src/Download.php`: the signed link and the download.
* `src/Controls.php`: the markup and the assets.
* `src/Rest/Controller.php`: start, batch, cancel and status.
* `src/Background/`: the queue (`Queue`, `Scheduled`) and a chunk (`Chunk`).
* `src/Utils/Runtime.php`: hook, handle and route names.

## Requirements

* PHP 8.3 or later
* WordPress 7.2 or later
* Action Scheduler 3.6 or later and `sugarcommerce/jobs`, for the background

## License

GPL-2.0-or-later
