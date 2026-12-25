# Changelog

All notable changes to Sediment are recorded here. The format follows
[Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and the project follows
[Semantic Versioning](https://semver.org/spec/v2.0.0.html).

**Sediment is in alpha.** Releases are cut when a meaningful body of work is
ready rather than per change, so each one carries real features. Public
interfaces — including the manifest schema — may still change before 1.0.

## [0.18.0] — 2026-12-25

Names the code does not spell out. A plugin that builds an option name while it
runs leaves nothing to read in its source, but the finished name is often in the
site's own database.

### Added

- **Likely owners** in the WordPress plugin. A stored option, table or scheduled
  event that no code names is matched to the plugin whose own names start with
  the same words, provided it has at least three of them and nine in ten of all
  the names that do. The reason is shown next to it. Likely owners are marked as
  such, listed apart from proven items, and never counted or graded.
- The rule was chosen by measuring it on simulated sites drawn from 4,300
  plugins in the Index, hiding one name at a time. It found the right plugin for
  84 in 100 and named the wrong one for about 1 in 1,000. For a plugin that is no
  longer installed, about 1 in 100 of its names were credited to another, nearly
  always an add-on sharing a parent's name.
- **Widgets.** A class that extends `WP_Widget` is reported with the
  `widget_*` option WordPress keeps it in. WordPress writes that row as soon as
  the widget is registered, and loads it on every request.
- **Options written with raw SQL**, `INSERT INTO {$wpdb->options}` and
  `REPLACE INTO`, with or without `$wpdb->prepare()`, one row or several.
- **Filters inside a plugin's item list**: what stays on delete, what is in the
  database, what is likely, and a search by name.
- **Registered settings.** Names passed to `register_setting()`, and Customizer
  settings stored as options, are noted by the scan (`settings` in
  `Scanner::finish()`). Registering writes nothing, so they are not in the
  manifest and do not affect a grade; the WordPress plugin uses them to say whose
  a stored row is.

### Changed

- In the plugin's Database view, an owner known only from the start of a name is
  marked as likely. It used to be shown as certain.
- The Database view says "WordPress" for what WordPress itself stores, and "Not
  known" where it used to show a dash.
- Where two wildcard names match, the longer one decides, not the first found.
- Themes, must-use plugins and single-file plugins are named as owners too.
- Because widgets and raw SQL now count, a plugin that leaves such rows behind
  can get a lower grade than before. None of the ten golden plugins did.

### Fixed

- A scan left half-finished by an older version of the plugin is read again from
  the start, instead of being finished under the new version's name.
- WordPress's own `wp_privacy_personal_data_cleanup_requests` event is recognised
  as core.
- A name stored by two installed plugins was credited to whichever was read
  last. It is now credited to neither.

## [0.17.0] — 2026-12-25

The WordPress plugin now carries the analyzer itself, so it no longer depends on
the Index to know a plugin.

### Added

- **Scan this site.** On PHP 8.1 or newer, the WordPress plugin reads every
  installed plugin, must-use plugin, drop-in and theme with the full analyzer,
  on the server itself. Premium, custom and brand-new plugins get the same
  answer the Index gives, for the exact version installed. Nothing is sent
  anywhere, and nothing runs until an administrator starts it.
- What is found that way names the file and line that proves it. A theme's
  Customizer settings have none, because WordPress itself stores them.
- A scan works a few seconds at a time and stores where it got to, so it can be
  left and carried on with. A step the host ends early is retried in smaller
  steps; a file that cannot be read within the host's limits is left out, and
  the result then says it is incomplete and carries no grade.
- A result is marked out of date once its plugin is updated, with a button to
  scan that plugin again.
- `Scanner::start()`, `advance()` and `finish()` split a scan into steps, with
  `ScanState` holding everything in between. `scan()` is the three in a row.
- `bin/build-wordpress-plugin.php` assembles the plugin: the screen, the
  analyzer from `src/`, and PHP-Parser under its own namespace so it cannot
  clash with a copy another plugin loads. Everything stays readable source.
- CI runs the packaged analyzer on PHP 8.1 at 256 MB, pausing every half second,
  and requires the ten golden manifests to come out identical.

### Changed

- What a file will need to parse is estimated from its tokens instead of its
  size. The old figure skipped large files of long strings that would have fit,
  and let through dense data files that did not.
- The GitHub release and wordpress.org now carry the same zip, built once and
  checked against its published checksum before it is sent.
- On PHP 7.4 to 8.0 the WordPress plugin keeps the Index lookup and the quick
  scan, as before.

### Fixed

- A folder that could not be opened was left out without a word, so a plugin
  could be graded on part of its code. It now counts as skipped.
- A file that could be read in the first pass but not in the second was passed
  over silently. It is now reported as skipped.

## [0.16.2] — 2026-12-14

### Changed

- WordPress plugin: tested with WordPress 7.2, which the live WordPress check
  now installs. The plugin was approved for the wordpress.org directory, and
  this is the first version published there.
- Each release now also publishes the plugin to wordpress.org: the code to
  `trunk` and `tags/<version>`, and the directory page's icons, banners and
  screenshots to `assets`. It needs an `SVN_PASSWORD` repository secret and
  refuses to overwrite a version already published.

## [0.16.1] — 2026-12-07

### Fixed

- WordPress plugin: the quick scan refused themes kept in a theme directory
  registered with `register_theme_directory()`, because it only trusted the
  default themes folder. Each theme's own root now counts.
- WordPress plugin: a theme kept one folder down, such as `collection/example`,
  had its Customizer settings reported as `theme_mods_example`. WordPress names
  them after the full `collection/example`, and so does the quick scan now.

### Changed

- WordPress plugin: the readme's External services section describes the Index
  lookup as a service, with the exact address, that no account is needed, and
  why the Index cannot ship inside the plugin. The plugin's own files load
  through `plugin_dir_path()`.

## [0.16.0] — 2026-12-06

The analyzer reads three more patterns, and the WordPress plugin reaches past
the Index. The published Index was not rebuilt for this release; the next run
picks the analyzer changes up.

### Added

- **Keys built with `sprintf()`.** The analyzer resolves a `sprintf()` key as
  far as its format and arguments are written out — `%s`, numbered `%1$s` and
  integer-literal `%d` — and ends it in a pattern at the first part known only
  at run time.
- **Options written with `$wpdb->insert()` and `$wpdb->replace()`.** A row
  inserted straight into the options table is an option, with its autoload
  column read like any other. Action Scheduler's lock options are the first
  catch, in WooCommerce.
- **Tables from schema strings built in a helper.** `dbDelta(self::get_schema())`
  names nothing at the call, so the analyzer now also reads the
  `CREATE TABLE {$wpdb->prefix}…` statements in a file that runs schema SQL.
  WooCommerce goes from no named tables to 29; its grade is unchanged, since
  its cleanup is switched off by default either way.
- **A quick scan in the plugin.** Premium and custom plugins, must-use
  plugins, drop-ins and themes are not in the Index, so the plugin can read
  their PHP files on the server with PHP's tokenizer and name what they store
  and what their `uninstall.php` removes. It is never graded and the screen
  says what it cannot see. Measured against the analyzer on the ten golden
  plugins, it names 60% of what the analyzer finds, 98% of what it names the
  analyzer names too, and it never credits a cleanup the analyzer does not; a
  test keeps those figures honest. It never runs, includes or changes a file,
  reads nothing outside the plugin, must-use, theme and drop-in locations, and
  sends nothing anywhere.
- **A Coverage view in the plugin:** everything installed, whether each answer
  comes from the Index or a quick scan, the wordpress.org plugins the Index
  does not have yet as a list to copy (told apart from premium and client
  plugins by WordPress's own update check, so their names stay off it;
  sending the list from the plugin is planned; nothing is sent today), why
  the full analyzer sees more, and how to contribute. A new issue template
  takes Index requests.

### Changed

- **A calmer plugin screen.** The header is flat, only the "left behind"
  figure keeps its colour, grade stones and bars lose their gloss, and table
  headings are no longer shouted in capitals.
- The plugin keeps its quick-scan results in a second option,
  `sediment_scan_cache`, which never autoloads and is removed on uninstall.

## [0.15.0] — 2026-12-06

A release of the WordPress plugin; the analyzer and the Index are unchanged.

### Added

- **A Database view in the plugin.** It shows what the site loads on every
  request against the size at which Site Health starts to warn, which
  looked-up plugin is responsible for how much of it, the largest autoloaded
  options and who stores each, and every scheduled event with the plugin it
  belongs to and whether anything on the site still listens for it.
- **Autoload weight per plugin.** Each plugin in the list shows how much of
  what it stores loads on every request, and the list sorts by it.
- **Wider presence checks.** Transients, cron events and exact meta keys are
  now checked against the site's database, alongside options and tables.
- **A Site Health check** for scheduled events nothing listens for, added
  once the site has been looked up. It reads only the site itself.

### Changed

- **The plugin has its own admin menu item, Sediment,** in place of
  Tools → Plugin Leftovers, and a new look: a dark header carrying the site's
  figures and core sample, Plugins and Database views, and a redrawn mark (a
  drilled core cut to show its layers) used for the menu icon, the
  wordpress.org icon and banners, and the screen itself. The listing has new
  screenshots, and the readme now names the wordpress.org account that will
  publish it.

## [0.14.1] — 2026-12-06

### Fixed

- **Core options are no longer attributed to plugins.** `auto_update_plugins`
  and `auto_update_themes`, written by plugins that manage updates, and the
  recovery-mode, site-logo and Customizer options core keeps for itself, were
  missing from the core list, so UpdraftPlus and Yoast SEO were shown as
  creating `auto_update_plugins`. They now appear under `modifies_core`; no
  grade changes.

### Changed

- **The WordPress plugin has a visual identity and a redesigned screen.**
  Tools → Plugin Leftovers now opens with a core sample of the whole site and
  draws each plugin's footprint as a layered bar to one scale, with sorting,
  filtering and every item listed by name, what stays first. The Plugins
  screen notes what each looked-up plugin leaves behind when deleted, and a
  long plugin list is looked up over several runs instead of timing out. The
  wordpress.org icon, banners and screenshots live in
  `wordpress-plugin/assets`, and `wordpress-plugin/brand/BRAND.md` records the
  mark, palette, type and voice.

## [0.14.0] — 2026-12-06

Sediment now meets people where their plugins are: in a zip, on
wordpress.org, or installed on a WordPress site. The manifest schema is
unchanged.

### Added

- **Scan a zip or a wordpress.org plugin directly.** Every command that takes
  a plugin — `scan`, `grade`, `check`, `uninstall`, `diff` — also accepts a
  `.zip` file or `slug@version` (`akismet@latest`, `akismet@5.3.1`). A zip is
  unpacked with the same refusals as a download (entries outside the archive,
  symlinks, a size ceiling) into a temporary directory that is removed
  afterwards; downloads are cached in `$SEDIMENT_CACHE`, or `sediment-plugins`
  in the system temp directory. The manifest names the plugin by its slug
  rather than the directory it landed in, and its `plugin.source` says `zip`
  or `wordpress.org`. A bare name is never looked up online, so a mistyped
  path still fails as not found.
- **A WordPress plugin.** `wordpress-plugin/sediment` adds **Tools → Plugin
  Leftovers**: each installed plugin with what the Index says it leaves
  behind, which of that it removes on uninstall, and which of its options and
  tables are in the site's database right now. It is read-only, needs PHP 7.4,
  sends nothing until an administrator clicks (and then only plugin slugs, to
  GitHub, as its readme discloses), says when the Index describes a different
  version than the one installed, and never shows a plugin missing from the
  Index as clean. It grades A under Sediment itself. CI lints it on PHP 7.4,
  runs wordpress.org's Plugin Check on it, and exercises it against a real
  WordPress; each release attaches it as `sediment-wordpress-plugin.zip`.

### Changed

- **The Index files manifests in two-letter folders.** The published dataset
  now uses `manifests/<first two letters>/<slug>.json`
  (`manifests/ak/akismet.json`): GitHub shows at most 1,000 entries per
  directory, so the flat folder hid nearly four in five manifests in the
  browser. **Anyone fetching `manifests/<slug>.json` from the `index-data`
  branch needs the new path.** `sediment index` reads either layout.
- **The Index covers 6,000 plugins.** `scripts/index-repin.php --grow-to=N`
  adds the most popular wordpress.org plugins not already pinned, at their
  current versions; the list grew from 4,875 to 6,000. The population is the
  earlier pinned set plus the next most popular, so figures from the December
  run and the next one describe different sets of plugins.

## [0.13.1] — 2026-12-05

### Fixed

- **A file too big to parse in the memory left no longer ends the scan.**
  Tokenising costs up to ~280 times a file's size — TCPDF's font tables,
  1.5 MB array literals bundled by several plugins, need about 400 MB each —
  and four plugins in the 0.13 Index run died at batch's 512 MB cap. A file
  that would need more than the memory still free under `memory_limit` is now
  skipped with an `E_SIZE` entry and counted in `files_skipped`, and the rest
  of the plugin is scanned as usual. Memory PHP freed but kept for reuse is
  handed back first, so a big file earlier in the scan does not make later
  ones look too large.

## [0.13.0] — 2026-12-05

A stabilization release ahead of 1.0: faster scans, keys read in more of
the shapes real plugins write them, and CI output a pull request can show.
The manifest schema is unchanged.

### Performance

Scans are **4 to 10 times faster**, and every manifest in the golden corpus is
byte-for-byte what the slower code produced. On the same machine, before →
after: WooCommerce 195s → 44s, Yoast SEO 69s → 9s, Wordfence 52s → 5s,
UpdraftPlus 19s → 5s. The ten-plugin golden corpus runs in about 2½ minutes
instead of 14.

- **One walk of the tree for every detector.** The eleven detectors used to be
  eleven visitors, each called for every node of every file and each redoing
  the same scope bookkeeping. A single pipeline now tracks the scope once per
  node and shows the detectors only the calls, assignments, `if`s, and
  includes they read.
- **Files are parsed once when memory allows.** Syntax trees from the first
  pass are kept for the second up to a budget sized to the headroom under
  `memory_limit`, so most plugins are parsed once instead of twice. Past the
  budget files are re-read as before; WooCommerce still scans within a
  128 MB limit.
- **Internal lookups no longer print source.** Every assignment was resolved
  by every detector, and each unresolved right-hand side was pretty-printed
  for a report nothing read.

### Added

- **`check --format=github` and `--format=sarif`.** `github` writes one
  workflow annotation per artifact left behind, on the line that creates it,
  so a pull request shows the footprint inline; `sarif` writes the same
  findings as SARIF 2.1.0 for code scanning, alone on stdout. Exit codes are
  the same in every format.
- **More of what plugins write is read:** `add_blog_option`/`update_blog_option`,
  `add_user_option`/`update_user_option` (keyed `{prefix}<name>` unless global,
  as WordPress stores them), `maybe_create_table()`, and `dbDelta()` given an
  array of statements.
- **More cleanup is credited:** `delete_blog_option`, `delete_user_option` in a
  loop, `remove_cap` on a role or on `WP_Roles`, `$wpdb->delete()` on the
  options or a meta table keyed by its key column alone, and `rmdir()` /
  `$wp_filesystem->rmdir()` on the directories the plugin created.
- **The uploads directory is a root.** `wp_upload_dir()['basedir']`, directly or
  through a local holding `wp_upload_dir()`, is reported as `{uploads}/…`
  instead of an unresolved write — the directory most plugins create.
- `scripts/index-repin.php` refreshes the Index's pinned versions and drops
  plugins wordpress.org has closed, for when old archives are no longer
  served.

### Fixed

- **Namespaced constants resolve and no longer collide.** `namespace Acme;
  const KEY = 'x';` defines `Acme\KEY`; two namespaces with the same short
  constant used to poison each other, and `\Acme\KEY` never resolved.
- **Enum, interface, and trait keys resolve.** `Key::Settings->value` reads a
  backed enum case (while `Key::Settings` alone, an object, does not),
  interface and enum constants are collected, and `self::KEY` inside a trait's
  own body resolves.
- **`__NAMESPACE__` resolves,** so `register_uninstall_hook(__FILE__,
  __NAMESPACE__ . '\uninstall')` is recognised as an uninstall routine.
- **A static property written from outside its class is no longer trusted.**
  `Keys::$prefix = $_GET['x']` in another class, or in top-level code, now
  makes `Keys::$prefix` dynamic.
- **Wrappers are followed through more calls.** `(new Store())->put('key')` and
  a subclass or trait user calling an inherited method count as calls to the
  wrapper. A method also called on an object of unknown class keeps its
  unresolved write in the report instead of claiming its callers are all known.
- **A wrapper that branches on its key is not expanded past the branch.**
  Yoast SEO's importer writes `update_post_meta($id, $new_key)` only when the
  key starts with `_`; every other key goes elsewhere under a prefix. Expanding
  all of its callers' keys at that line reported `focuskw` and friends as post
  meta Yoast never writes, and would have put them in a generated
  uninstall.php. A parameter compared or tested by value (`===`, `substr`,
  `in_array`, …) now stops expanding; a check that only rejects an empty value
  does not.

### Index

The Index's pinned list is refreshed to the versions wordpress.org serves
today: 2,926 plugins re-pinned, and 124 that wordpress.org has since closed
dropped, leaving 4,875. Four months after pinning, 141 pinned versions could
no longer be downloaded and the run's coverage gate rightly refused to
publish.

## [0.12.0] — 2026-10-20

A hardening release that finishes the 0.11 audit: multisite, the exit-code
contract, and the pipeline that fetches, scans, and publishes. No grade in the
golden corpus moved. The recorded manifests changed in two ways. Network
options in six of the ten plugins now read `autoload: "no"` where they read
`"unknown"`, because WordPress never autoloads them. Four WooCommerce network
options are no longer credited as cleaned: WooCommerce writes them with
`update_site_option()`, which on a network is the `sitemeta` table, but its
uninstall routine deletes only from the options table.

### Changed

- **Breaking: `check` and `diff` exit 2 for a usage or I/O error.** A missing
  plugin path, or a baseline that is missing, unreadable, not JSON, or not a
  manifest, used to exit 1, the same code as a failed gate. It now exits 2, and
  so does any command line that cannot be parsed (a missing argument, an
  unknown option). Exit 1 from `check` or `diff` now always means the plugin
  failed the gate. A CI step that treats any non-zero exit as failure is
  unaffected. See [`docs/stability.md`](docs/stability.md).
- **Removals are matched by scope.** On multisite, `update_option()` and
  `update_site_option()` write different tables, so `delete_site_option('x')`
  no longer credits `update_option('x')`, or the reverse. A bulk delete on the
  options table no longer credits a site transient, which a network keeps in
  `sitemeta`. On a single site the two share a table, but cleanup that only
  works there is not credited.
- **The generated `uninstall.php` cleans every site on a network.** Options,
  tables, cron events, transients, post, term and comment meta, roles, and
  Action Scheduler jobs are removed once per site, through `get_sites()` (with
  no 100-site limit) and `switch_to_blog()`, and so is user meta whose key is
  built on the table prefix. Network options and transients, other user meta,
  and drop-in and mu-plugin files are removed once. A single-site
  install runs the same code once.
- **`diff` catches the regressions the grade weighs most.** An option whose
  autoload rose (`no` to `yes` or `unknown`) is listed, and fails the diff
  unless the option is cleaned up. So is a coverage drop: a lower resolution
  rate, or more skipped files, than the baseline. A baseline without coverage
  is not compared on it. Re-record a baseline after upgrading: one saved by an
  earlier release can differ for reasons in the analyzer, not the plugin. From
  this release, an option written both with autoload off and without a flag
  now reads `unknown` and shows as autoload raised, and a removal in the other
  scope shows as no longer cleaned.
- **The manifest and the grader agree on autoload.** Both keep the worst claim
  any write makes, `yes` over `unknown` over `no`. A key written once with
  autoload off and once without a flag was shown as `no` but graded as
  `unknown`. A network option is reported as `no`, which is how the grader
  already weighed it.
- **Drop-ins and mu-plugins classify only where WordPress loads them.**
  `wp-content/cache/db.php` is not a drop-in and `mu-plugins/lib/x.php` is not
  a must-use plugin, so neither is reported or deleted. `blog-deleted.php`,
  `blog-inactive.php`, `blog-suspended.php`, `php-error.php`, and
  `fatal-error-handler.php` are now recognised as drop-ins.

### Fixed

- **A truncated manifest is no longer trusted by `--resume`.** `batch` writes
  each manifest to a temporary file and renames it into place, and resumes past
  a plugin only when its manifest reads back whole. The Index shard script
  applies the same check.
- **PHP notices can no longer corrupt a batch child's manifest.** The child
  sends them to stderr, and a child whose output still is not a manifest is
  reported with the first line it printed.
- **Errors go to stderr** in `scan`, `grade`, `fetch`, `check`, and `diff`, so
  `scan --json > manifest.json` and `fetch --quiet-path` never mistake an
  error message for output.
- **Directories named with `[`, `]`, `*` or `?` are read literally** by `batch`
  and `index`, which used `glob()` and found nothing under them.
- **`fetch` reports the real reason a download failed** when it falls back to
  PHP's stream wrapper, with a hint about the CA bundle setting when the
  failure is a certificate problem.

### Security

- **The unversioned fallback archive must prove its version.** When a pinned
  version has no versioned zip, `fetch` falls back to the current release's
  zip, which may already be newer than the version the API reported a moment
  earlier. It now refuses that archive unless the plugin's `Version:` header
  matches the pin. Versioned archives are fixed to their tag by URL and are not
  checked.
- **`fetch` only speaks HTTPS.** A plain-HTTP URL is refused, curl will not
  follow a redirect to any other protocol, and the stream wrapper refuses a
  response that was redirected through plain HTTP. Slugs and versions are
  anchored with `\z`, so a trailing newline no longer passes validation.
- **Every third-party GitHub Action is pinned to a commit SHA**, including the
  ones in the release job that hold a write token and a signing identity.
- **The live WordPress test runs a pinned, checksummed release** instead of
  whatever `latest.tar.gz` serves that day.
- **The Index gate counts coverage against the pinned plugin list.** Stale
  manifests can no longer stand in for missing ones, and the run fails when
  more pinned plugins are missing than the floor allows. A resumed shard keeps
  the provenance its interrupted run recorded.

## [0.11.0] — 2026-10-20

A safety and accuracy release. The safety fixes close ways Sediment could name,
credit, or emit something the source did not prove. The grading changes credit
cleanup that real plugins perform and Sediment used to miss. Published grades
will move: in the golden corpus, cron events cleared on deactivation now count
for Akismet, Wordfence, and WooCommerce, and so do WooCommerce's bulk option
deletes. WooCommerce's cleanup is now reported as conditional on
`WC_REMOVE_ALL_DATA`, as it should have been.

### Changed

- **Cleanup in a deactivation hook counts.** WordPress deletes only inactive
  plugins, so `register_deactivation_hook` always runs first. Cron events,
  Action Scheduler jobs, transients, and rewrite rules cleared there are now
  credited, including from a closure. Data deleted on deactivation is still not
  credited. A plugin that clears everything that way is no longer graded F for
  lacking an uninstall routine.
- **Uninstall code is followed through calls.** `Uninstaller::run()`,
  `(new Teardown)->go()`, `$this->drop()`, and plain helper functions are
  followed however deep they go, not just one hop from `uninstall.php`.
- **Bulk deletes are credited.** `DELETE FROM {$wpdb->options} WHERE option_name
  LIKE 'acme\_%'` credits every option and transient it matches. The same applies
  to `sitemeta` and the meta tables, and to the `prepare()` + `esc_like()` form.
  A WHERE with an `AND` is not credited, because it may narrow the delete.
  `DROP TABLE a, b` now credits every table in the list.
- **Loops over literal arrays resolve.** `foreach (['a', 'b'] as $key)
  add_option($key)`, and the same over a local array or its string keys, now
  yields one resolved finding per element, for creates and removals alike.
- **More cleanup gates are recognised.** Cleanup gated through a plugin's own
  settings layer (`Settings::get('remove_data')`) or a wp-config constant
  (`WC_REMOVE_ALL_DATA`) is now reported as conditional. A gate must name a
  data-removal setting, so `is_multisite()` or `function_exists()` around the
  removals never counts.
- **WordPress's own data is no longer blamed on plugins.** Core roles,
  capabilities (`read`, `edit_posts`, …), post types, taxonomies, profile and
  attachment meta (`first_name`, `_wp_page_template`, …), and about 40 more core
  options are reported under `modifies_core`. `wp_roles()->add_cap($role, $cap)`
  no longer reports the role name as a capability.

### Added

- `check --min-coverage=<percent>` fails a plugin when too few of its write
  calls resolve. A plugin whose keys are all built at runtime has nothing
  confident to grade, and should not pass a gate on an empty A.

### Fixed

- **A wrapper that rewrites its parameter is no longer expanded to its callers'
  keys.** `set($name) { $name = 'acme_' . $name; update_option($name, …); }`
  called as `set('enabled')` was reported as the option `enabled`, and a
  generated uninstall.php would have deleted that key, which may belong to
  another plugin. A parameter now expands only while it still holds what
  the caller passed.
- **Generated uninstall.php comments can no longer be turned into code.** A
  post type, taxonomy, or capability name containing a closing PHP tag ended
  the comment it was written into, and anything after it ran on uninstall.
- **Drop-ins are deleted only if the plugin still owns them.** `object-cache.php`,
  `advanced-cache.php`, and `db.php` are slots plugins share. The generated
  routine now removes the file only while it still contains the plugin's name,
  rather than deleting whatever another plugin has put there since.
- **Removing meta from a single object no longer credits the key everywhere.**
  `delete_post_meta($id, 'k')` and `delete_metadata()` without `$delete_all`
  count as cleanup only inside a loop or callback that plausibly visits every
  object.
- **A first-class callable no longer discards a file's findings.** With
  assertions enabled, `strlen(...)` anywhere in a file threw inside the
  detectors and every finding in that file was lost.
- **Keys that are not valid UTF-8 no longer produce an empty manifest.** A
  Latin-1 source file made `scan --json` print nothing and exit 0. The bad byte
  is now replaced with U+FFFD, and any other encoding failure is an error.
- **`batch` exits 1 when any plugin could not be scanned**, and a child that
  timed out while starting is recorded as `timeout` rather than `error`.
- **`fetch` enforces the unpacked-size ceiling on the bytes it actually
  inflates**, not on the sizes an archive declares about itself. It also
  refuses symlink entries and unreadable entries, and leaves nothing
  half-unpacked in the cache.
- **Long concatenations no longer stall a scan.** Resolving a chain cost time
  quadratic in its length, so a generated 800-term SQL builder took about 20
  seconds and a 3000-term one several minutes. It is now linear, and a chain
  of more than 256 pieces is reported as dynamic.
- **One syntax error no longer costs a whole file.** The file is still recorded
  as an `E_PARSE` error and counted in `files_skipped`, but whatever the parser
  can recover is scanned for creates. Cleanup in such a file is never credited,
  because PHP will not run a file that does not parse.
- **Excluded directories match regardless of case**, so `Tests/` and `Vendor/`
  are skipped like `tests/` and `vendor/`. A block's `build/<block>/render.php`
  is now read, since WordPress loads it from there. Symlinked PHP files are no
  longer read.

### Security

- The release workflow runs the full test suite and publishes only if it
  passes. Write permission is limited to the publishing job.
- Index shards, which unpack thousands of third-party archives, run with a
  read-only token that is not saved to `.git/config`. Only the job that
  publishes the dataset can write.

## [0.10.0] — 2026-08-23

### Added

- **Drop-in and must-use plugin detection.** A plugin that writes
  `advanced-cache.php`, `object-cache.php`, or any other file WordPress loads
  from wp-content, or drops a `.php` file into `mu-plugins/`, is now reported —
  and capped at grade D, because those files keep executing after the plugin is
  deleted. Generated uninstall routines remove them with `wp_delete_file()`,
  roots rebuilt from their constants. The manifest gains `dropins` and
  `muplugins` groups; schema version is now **2.1**, additive over the frozen
  2.0 per the rules in stability.md.
- **Cleanup credit follows require chains.** WordPress runs only the plugin-root
  `uninstall.php`, but a real teardown is often split across files pulled in with
  `require` — top-level code in those files runs on uninstall just the same, and
  its removals are now credited. Previously such plugins graded dirtier than they
  were.
- **Trait members resolve.** Constants and literal property defaults declared in
  a trait now compose into every class that uses it — PHP's own lookup rule — so
  `self::PREFIX . 'key'` through a used trait resolves instead of degrading.
- **Magic constants resolve as key seeds:** `__CLASS__`, `__METHOD__`,
  `__FUNCTION__`, and `Foo::class` / `self::class`. Call-site-dependent constants
  (`static::class`) stay dynamic by design.
- **Two more write paths detected:** `wp_reschedule_event` (shares the schedule
  signature) and the WP_Filesystem abstraction's `$wp_filesystem->mkdir()`.
- **Stable error codes** on every degraded-file entry: `E_PARSE`, `E_IO`,
  `E_SIZE`, `E_INTERNAL` — documented in stability.md alongside the exit codes.
- **CI hardening in kind:** PHPStan at level max behind a committed baseline,
  byte-identical-output and Windows smoke jobs, `composer audit`, Renovate with
  action digest pinning, and release checksums with build provenance
  attestations.
- Batch refuses to run twice over one output directory: an advisory flock
  replaces the interleaved-manifests race `--resume` could not survive.

### Changed

- First-class callable writes (`update_option(...)`) are recorded as `dynamic`
  findings across every detector rather than silently dropped, so coverage says
  what was seen.
- A fully resolved `dbDelta` body whose CREATE statements are all TEMPORARY
  records nothing: a scratch table dies with the request.
- Generated uninstalls report leftover capabilities as guidance comments instead
  of dropping them silently; which role holds a cap is not statically
  attributable, and `remove_cap()` on the wrong role does nothing.

### Fixed

- Backticks in generated `DROP TABLE` identifiers are doubled at run time, so no
  table name — from source or from a site's prefix — can break out of the quoted
  identifier.
- Files over 8 MB are recorded as errors and skipped instead of parsing; one
  minified blob cannot end a batch child.

## [0.9.0] — 2026-08-16

Public. This is the release the project has been building toward since 0.1:
the **Index** exists — one manifest for every one of the most popular plugins
on wordpress.org, a reverse lookup that traces a leftover database row back to
the plugin that wrote it, and the tooling that lets anyone rebuild the whole
dataset from a pinned list. The dataset lives on the
[`index-data`](https://github.com/SNO7E-G/Sediment/tree/index-data) branch,
dedicated to the public domain under CC0; the analysis of what it shows is in
`docs/index.md`.

### Added

- **`sediment index <manifests-dir> --out <dir>`** builds the Index artifacts
  from any directory of manifests, in one pass and constant memory:
  - `reverse-lookup.json` — every artifact `type:key` mapped to the sorted
    list of plugins whose source creates it. This is the file the project
    exists to produce: it turns a stray `smk_last_sync_ts` row into "that
    belongs to a plugin you removed years ago", with `sources` lines in the
    per-plugin manifest to prove it.
  - `stats.json` — dataset-wide aggregates: grade distribution, pooled
    resolution over every write call, artifact totals split cleaned/left,
    left-behind counts per artifact type, and how many plugins ship any
    uninstall path at all.
  - `qa.json` — the report the dataset must pass to be published.

  The QA gate treats **every** category as a build-stopper and exits non-zero
  rather than let a violating dataset be written: a WordPress core artifact
  attributed to a plugin as removable (the misattribution this project exists
  to prevent, re-checked here rather than trusted), a manifest off the frozen
  `2.x` schema major, one truncated past recognition, or one whose scan read
  zero files — a pipeline mistake wearing an A grade, since a WordPress plugin
  without PHP does not exist.

- **`batch --jobs N`** scans up to N plugins concurrently. Each plugin keeps
  its own child process, wall-clock `--timeout`, and `--memory-limit`; the
  pool only changes how many run at once. Tallies and manifests are
  independent of completion order, so a `-j8` run and a `-j1` run produce
  byte-identical reports — parallelism buys wall-clock and nothing else,
  which is exactly what a five-thousand-plugin run needs. One subtlety is
  load-bearing and covered by a test: the pool asks `isRunning()` *before*
  `checkTimeout()`, because Symfony caches process status — asked the other
  way round, a child finishing right at the timeout boundary reads as timed
  out and its perfectly good manifest would be thrown away.

- **The Index run is a workflow, not a ritual.** Pushing the `index-run`
  branch (or dispatching by hand) runs the whole thing on CI: ten shard jobs
  fetch and scan the pinned list in parallel — round-robin sharding spreads
  the heavyweights evenly — staging every plugin under a directory named
  exactly by its wordpress.org slug, the pipeline rule the 500-plugin pilot
  recorded. An assemble job then merges the shards and stands three gates
  between the run and publication: coverage below 99.5% of the pinned list
  refuses to build, `sediment index` applies its QA gate, and only then is
  the dataset force-pushed to `index-data` as a single CC0 snapshot with its
  provenance attached.

- **The dataset's provenance is part of the dataset.** The exact list scanned
  is committed at `scripts/index-plugins.json` (4,999 distinct slugs, each
  pinned to the version current on the pin date), and `provenance.json` on
  the data branch records the sha256 of every archive fetched, so any entry
  can be re-derived and checked byte for byte. `fetch-failures.json` names
  anything the run could not obtain, because a dataset that hides its holes
  overstates itself.

### Fixed

- The golden corpus's core-artifact check derived finding types by trimming a
  trailing "s" from group names, which turned `capabilities` and `taxonomies`
  into types nothing matches — making the check vacuous for those two groups.
  It now uses the manifest's own type map, published as `Manifest::TYPE_KEYS`
  so every consumer of a manifest reads groups back with the real mapping
  instead of re-deriving it.

### Security

- **`fetch` refuses hostile archives before a single byte is extracted.**
  Both checks read only the zip's entry table, so nothing touches the disk
  before the verdict:
  - an entry whose path escapes the extraction directory (`../x`,
    an absolute path, a drive-letter prefix — the zip-slip family) rejects
    the whole archive rather than trusting PHP's extraction to sanitise it;
  - an archive claiming more than 1 GB unpacked is refused as a bomb — the
    largest legitimate plugins unpack to well under a fifth of that, and
    extracting a bomb fills the disk mid-batch. The ceiling is a constructor
    knob, because it is a judgement rather than a law.

### Measured

Ten CI runners scanned the pinned 4,999 plugins in **13 minutes 42 seconds**,
end to end, publishing **4,995 manifests with zero QA violations** — the
"zero WordPress core artifacts" assertion the roadmap demanded now holds
across every published manifest, enforced at build time. One plugin's archive
had left wordpress.org between pin and fetch; three were lost to scan
failures whose reports this first run did not preserve (the workflow keeps
them now).

What the dataset says, in one paragraph: 74,583 attributed artifacts, of
which **5.3% are removed on uninstall**; 4,165 autoloaded options, 2,685 cron
events, and 538 custom tables among the 70,647 left behind; **only 210 of
4,995 plugins remove everything they create**, while nearly 44% ship no
uninstall routine at all. Pooled resolution is 77.1% over 157,502 write
calls — between the corpus's 78% and the pilot's 75.2%, three measurements
telling one story. And the pilot's claim that grade B is empty in the wild
did not survive scale: eleven plugins remove everything conditionally. The
full account is in `docs/index.md`.

## [0.8.1] — 2026-08-16

The pilot. The roadmap gated 0.9 on an unannounced run over the top 500
wordpress.org plugins whose job was to break the pipeline and the schema while
breaking was cheap. It ran: **500 of 500 scanned unattended in 83 minutes with
zero failures, hangs, or timeouts, and all 500 manifests valid against the
frozen 2.0 schema.** No schema change is demanded. `docs/pilot.md` records the
run and the first ecosystem-scale numbers — among them, that only 18 of the
top 500 plugins remove everything they create.

The real world pushed back exactly twice, both in `fetch`, both fixed here.

### Fixed

- **`fetch` now survives a plugin that keeps no per-version archive.** About a
  tenth of the top 500 have only the unversioned zip of their current release
  on wordpress.org, so the pinned download 404'd. It falls back to that zip —
  strictly when the pinned version *is* the current one, because anything else
  would silently deliver different code than was asked for.
- **`fetch` now retries a rename a virus scanner is sitting on.** On Windows,
  freshly-extracted files are routinely still held open by the scanner, which
  failed the move into the cache for 54 of 500 plugins — spuriously, as a
  moment's retry proves. It retries briefly before concluding the move truly
  cannot happen.

## [0.8.0] — 2026-08-11

Contract. The manifest has been the input to everything downstream since 0.2;
this release makes that dependable rather than incidental. It also finishes the
batch hardening 0.7 promised, so a run over thousands of plugins can actually
be left alone.

### Added

- **The manifest schema is now a published contract.**
  `schema/manifest.schema.json` (JSON Schema 2020-12) defines the document
  exactly, and the test suite validates every manifest it produces — the golden
  corpus and fixtures alike — against it, so the file and the output cannot
  drift apart. `schema_version` is bumped to **`2.0` and frozen**: manifests
  published under the mutable alpha `1.0` stay self-identifying, and from here
  a change to the document's shape is a breaking change and versioned as one.
- **`docs/stability.md`** — what you can build on (the manifest, exit codes,
  the CLI), what you cannot (terminal output, any given plugin's grade, the PHP
  classes), and the three-step deprecation policy nothing covered may skip.
- **`coverage` now reports `files_scanned` and `files_skipped`.** A resolution
  rate over the write calls found says nothing about the files that could not
  be parsed at all; both numbers now travel with the manifest so a consumer can
  weigh a grade by how much source actually stood behind it.
- **`batch` scans each plugin in its own child process**, under a wall-clock
  `--timeout` (default 300s) and a `--memory-limit` (default 512M). In-process,
  one pathological plugin — a parser blow-up, a file that exhausts memory, an
  infinite loop — took the whole run down with it; now it costs one manifest,
  and the `--report` records the failure with a machine-readable reason
  (`timeout` or `error`) and the child's actual complaint.

### Changed

- Failures in the `batch` report carry a structured `{reason, detail}` instead
  of a bare message string, so a run over thousands can be triaged by kind.

### Fixed

A full-source review before release found real defects; the two that matter
most were in the newest feature and the oldest safety promise respectively.

- **Wrapper resolution silently failed on multi-line calls.** The keys a
  wrapper's callers pass were stashed under the *argument's* line but read back
  under the *call's* — the same line only when the call fits on one. A wrapper
  written with each argument on its own line, which is exactly how the large,
  well-formatted plugins write, lost its expansion and stayed `dynamic`. The
  0.7 resolution numbers were formatting-dependent without anyone intending it.
- **One expansion slot per line invited cross-contamination.** A cron wrapper
  whose recurrence *and* hook both came from parameters could report the
  recurrence's values — `hourly` — as the names of scheduled hooks, and a
  `dbDelta` wrapper could report its callers' entire SQL strings as table
  names. Only the key argument of a detected call may expand now, stashed by
  the call that owns it; SQL and filesystem paths never expand at all, since
  their values only mean something after parsing.
- **A wrapper handed out as a callback no longer claims complete coverage.**
  WordPress calls hook callbacks itself, with arguments the source never
  shows. A function registered via `add_action`, written as `[$this, 'method']`,
  or made into a first-class callable now keeps its unresolved write in the
  report alongside the keys its visible callers pass.
- **Action Scheduler jobs scheduled with arguments were falsely credited as
  cleaned.** `as_unschedule_action($hook)` matches pending actions by their
  arguments, exactly like `wp_clear_scheduled_hook` — a job scheduled with
  arguments survives it and keeps firing after uninstall. Such jobs are now
  credited only to the blanket `as_unschedule_all_actions()`, mirroring the
  cron handling that has been in place since 0.3.
- **A newline in a scanned name could inject code into the generated
  `uninstall.php`.** Artifact names reported in the "intentionally not removed"
  comment were interpolated verbatim; a registered post type or directory name
  containing a newline ended the comment and turned the remainder into live
  PHP in a file people are told to ship. Names are flattened to one line now —
  the deletion calls themselves were already safe, built through `var_export`.
- **Scanned names could crash the report instead of appearing in it.** File
  paths and keys from the scanned plugin (and `--out`/`--report`/path options)
  were passed to the console formatter unescaped, so a name containing `<...>`
  markup threw mid-report on Linux, where those are legal filename characters.
- **`diff` accepted any JSON object as a baseline** and would report a
  regression that never happened against a file that was not a manifest at
  all. It now requires the fields a manifest cannot lack.
- **`fetch` trusted its cache and its inputs too far.** An unreadable checksum
  record silently reported an empty `sha256` for a cached plugin — it now
  re-fetches instead — and the version string, which ends up in a URL and a
  filesystem path, is validated the way the slug always was.
- **The same option written with autoload `no` and `unknown` now grades the
  same whichever write is seen first** — `unknown` counts as autoloaded, the
  safe direction, regardless of scan order.

Across the golden corpus these fixes changed exactly one document: WooCommerce's
two scheduled-sale actions lost a `cleaned` credit they had not earned — they
are scheduled per-product with arguments and nothing blanket-clears them at
uninstall. The other defects are proven by unit reproductions and happen not to
fire in the ten pinned plugins, which is the difference between "no impact" and
"no impact measured here".

## [0.7.0] — 2026-08-04

Reach. The corpus showed the largest plugins were the ones Sediment could say
least about, because they funnel every write through their own settings layer.
This release follows those writes one hop back to the callers — and reports
honestly that doing so bought less than the roadmap predicted.

### Added

- **One-hop wrapper resolution.** A write keyed on a function's parameter is
  resolved from the literals its callers actually pass, so `update_option($key,
  ...)` inside a settings helper now names the options it really writes. Handles
  the `self::$prefix . $key` shape the large plugins favour, follows plain
  functions, `$this->method()`, static calls, and calls through a *declared*
  type (a typed property or injected dependency) — reading types the author
  wrote rather than inferring them. Deliberately one hop, and never across two.
- **Removals resolve the same way.** A plugin that writes through a wrapper
  usually deletes through one too; expanding only the creates would have
  reported those keys as abandoned and cost plugins a grade for cleanup they do
  perform.
- **Coverage beside the grade.** Below 90% resolution, `grade` now says so and
  calls the letter a floor — what could not be read can only add to a footprint,
  never subtract from it.
- **`batch --resume`** skips plugins already scanned, so an interrupted run over
  thousands carries on instead of starting again, and **`batch --report`** writes
  the grade spread, resolution totals, and every failure with its reason to JSON.

### Measured

Pooled resolution moved **77% → 78%**, the corpus median **82% → 84%**, and six
of ten plugins now resolve at 80% or better rather than five. UpdraftPlus went
73% → 83%, Yoast SEO 62% → 64%; Akismet lost a point because an unresolved write
is kept alongside the keys found rather than replaced by them, which is the
honest accounting.

The ratio understates it. The feature surfaced **49 artifacts across the corpus
that were previously invisible**, 38 of them in UpdraftPlus, whose known
footprint more than doubled — a wrapper called with twenty literal keys was one
unresolved write before and is twenty named artifacts now.

It is still less than the roadmap predicted, and `docs/corpus.md` records why:
the unresolved remainder is mostly not wrapper parameters at all, but
runtime-assigned properties, keys arriving through interfaces and dependency
injection, and filesystem paths. The ">80% pooled" target remains open.

## [0.6.0] — 2026-07-31

Proof. Until now every correctness claim rested on hand-written fixtures and two
real plugins read by eye. This release checks Sediment against ten real, pinned
plugins on every push — and doing so immediately found two defects that fixtures
never would have.

### Added

- **`sediment fetch <slug> [version]`** downloads a plugin from wordpress.org
  into a local cache, recording a `sha256` so a pinned version is reproducible.
- **A golden corpus of ten pinned plugins**, spanning the grade range and the
  awkward shapes: from `classic-editor` (small and literal) through
  `wp-super-cache` (writes directories) and `redirection` (tables via its own
  schema layer) to `wordpress-seo` and `woocommerce` (3,500 scanned files, 789
  write calls). Their source is never committed — only the expected manifests,
  with the plugins fetched and cached in CI. Any change to what Sediment says
  about a real plugin now shows up as a diff instead of silently.
- `docs/corpus.md` — the corpus, the measured results, and the hand-verification
  notes, including what is knowingly under-detected.

### Fixed

- **Plugins were credited with creating WordPress core data.** Six of the ten
  corpus plugins listed core options — `active_plugins`, `blogname`,
  `admin_email`, `rewrite_rules` — under `creates`, and one listed a core cron
  hook. The writes are real, but modifying WordPress's own settings is not
  leaving something behind, and putting core keys in what a consumer reads as a
  removable set is precisely the misattribution this project exists to prevent.
  They are now reported under a new **`modifies_core`** section, and a
  corpus-wide test asserts no plugin is ever credited with creating core data.
- **A manifest was not the same document on every platform.** File paths were
  sorted with their native separators, and `\` and `/` sort differently against
  the characters between them, so `admin/x.php` and `admin\x.php` fall on
  opposite sides of `adminA.php`. The same plugin therefore scanned in a
  different order on Linux than on Windows, reordering every findings list.
  Paths are now normalised before sorting, and artifacts are ordered by key
  rather than by the order files happened to be read, so the document depends on
  its contents alone. Found by CI failing on a tree that passed locally.
- **A manifest did not survive a JSON round trip.** A resolution rate of exactly
  `1.0` encoded as `1` and decoded as an integer, so re-reading a manifest
  produced a different type than the scan that wrote it — enough to make `diff`
  report a change that never happened, and to give the Index two types for one
  field. All manifest encoding now goes through one method that cannot forget
  the flag. Found by the corpus, on exactly the two plugins that resolve
  completely.

### Measured

Resolution across the corpus: **median 82%, mean 81%, 77% pooled** across 1,226
write calls, with five of ten plugins at 80% or better.

The MVP target of ">80%" is therefore met per plugin and missed when pooled,
because the largest plugins are the least resolvable — Yoast SEO and WooCommerce
alone are three quarters of the corpus's write calls, and both funnel writes
through their own settings layers. Both numbers are published rather than the
target being tuned to whichever one flatters the tool. See `docs/corpus.md`.

## [0.5.1] — 2026-07-30

### Added

- **The generated `uninstall.php` is now proven against a real WordPress
  database, not just asserted.** A live check installs WordPress, lets a fixture
  plugin create one of every artifact type for real, generates the teardown
  Sediment would ship, runs it exactly as WordPress does, and compares full
  before/after snapshots of options, tables, metadata and roles.

  It removes every artifact the plugin created — including the timeout row a
  transient quietly writes alongside itself — and touches nothing else: a full
  core install is still standing afterwards. This was the project's central
  claim and the one acceptance criterion never actually tested.

  The check runs in CI on every push against a fresh WordPress and MySQL, and
  skips locally unless `SEDIMENT_WP_PATH` points at a configured install, so the
  unit suite stays runnable anywhere.

## [0.5.0] — 2026-07-30

Distribution. Sediment was finished but not obtainable: the README's first
instruction, `composer require --dev sediment/analyzer`, returned a 404, so
anyone following it failed at step one.

### Added

- **A self-contained `sediment.phar`, attached to every release.** One file, no
  Composer and no vendor directory — download it and run
  `php sediment.phar scan path/to/plugin`. That matters for an audit tool whose
  audience includes people who do not otherwise write PHP.
- **CI builds the PHAR and runs a real scan through it** on every push, checking
  the manifest it emits rather than only that the file exists. A binary that
  builds but cannot scan is worse than no binary.

### Fixed

- **The reported version was wrong in every manifest ever produced.** The
  application still identified itself as `0.1.0-dev` four releases on, and that
  string is stamped into each manifest as `analyzer_version` — so published data
  was mislabelled with a version that was never released. The version now tracks
  the changelog, and a test fails the build if the two ever disagree again.

## [0.4.1] — 2026-07-27

Stability and coverage, both driven by what real plugins actually do.

### Fixed

- **A scan no longer holds every syntax tree in memory.** Scanning Yoast SEO
  peaked at **242 MB** — past PHP's default 128 MB limit, so the scan died
  outright, and in a batch run one such plugin would have ended the whole job.
  Files are re-read for the second pass instead, which makes the cost of a scan
  proportional to the largest single file rather than the whole tree: the same
  scan now peaks at **36 MB** and finds exactly the same 123 artifacts. The
  trade is some time for a bound that holds, and a regression test pins it.

### Added

- **The multisite network option API** — `add_network_option`,
  `update_network_option`, and `delete_network_option`. Their key is the *second*
  argument, after the network id, which is precisely why they were invisible.
  Network options are never autoloaded, and a generated `uninstall.php` removes
  them with `delete_site_option`.
- **The generic metadata API** — `add_metadata` and `update_metadata`, which the
  typed `add_post_meta`-style helpers delegate to. `delete_metadata` was already
  credited as cleanup, so not detecting the create side left the two halves out
  of step. As with `register_meta`, the object type is resolved rather than
  guessed: an unknowable one emits nothing.

## [0.4.0] — 2026-07-27

The release where Sediment was first pointed at real plugins instead of
hand-written fixtures — and gained the commands for using it repeatedly and over
a whole collection.

### Added

- **`sediment diff <baseline.json> <path>`** compares a plugin against a manifest
  saved earlier and exits non-zero when the footprint got worse: a new artifact
  that is not cleaned up, one that stopped being cleaned up, or a worse grade.
  Adding data the plugin also removes on uninstall is not a regression. Commit
  the manifest and an accidental autoloaded option becomes a failing build rather
  than a discovery years later.
- **`sediment batch <dir>`** scans every plugin directory under a path, writing
  one manifest each plus a grade distribution and an overall resolution rate. A
  plugin that fails to scan is recorded and skipped, so one bad plugin cannot
  sink a run of thousands.

### Changed — resolution

Running against real plugins showed exactly where the resolution rate was going.
Members are now looked up the way PHP looks them up, which recovers the largest
missed buckets without loosening any safety rule:

- A constant or property declared on a base class resolves for subclasses that do
  not redefine it, and `parent::CONST` follows the recorded hierarchy.
- `static::CONST` resolves when no subclass in the plugin redefines it — exactly
  the case where late binding cannot change the value. When one does, it stays
  `dynamic` as before.
- `self::$prop` and `static::$prop` resolve.

Measured on Yoast SEO (1,680 files): **56.9% → 61.8%** of write calls resolved.

### Fixed

- **A write through `self::$prop` now poisons that symbol** just as `$this->prop`
  does. Previously a literal default survived a dynamic reassignment made through
  the static form, so a key could resolve to a value that never runs.

## [0.3.0] — 2026-07-26

Completes the grading rubric and the artifact surface. Grade B was published
from the start but could never be assigned, because nothing detected the
conditional cleanup it describes; that gap is now closed, and the last artifact
types the manifest reserved are detected.

### Added

- **Conditional cleanup detection, and with it grade B.** An uninstall routine
  gated on a stored setting — `if (!get_option('..._delete_data')) return;`, or
  the same removals wrapped inside the `if` — is now recognised, and the gating
  option and its default are reported in the cleanup block and the manifest.
  This is the plugin that is technically clean and practically dirty: the setting
  almost always defaults to off, so on a real site nothing is removed. Naming it
  B is more useful than folding it into A or C.

  A guard only counts when it actually gates cleanup — it bails out early, or a
  removal sits inside it — so an unrelated `if (get_option('schema') === 'v2')`
  in the same routine does not cost an otherwise clean plugin its A.
- **Directories** — `wp_mkdir_p` and `mkdir`, with `WP_CONTENT_DIR`,
  `WP_PLUGIN_DIR`, and `ABSPATH` rewritten to portable `{content_dir}`,
  `{plugin_dir}`, and `{abspath}` tokens, the same way `{prefix}` works for
  tables. A path that is only a root with nothing under it is skipped rather than
  reported as a directory the plugin created.
- **Rewrite rules** — `add_rewrite_rule`, `add_rewrite_endpoint`, and
  `add_rewrite_tag`. They weigh lightly: a rule is one entry in a single option
  and disappears on the next permalink flush.
- **Action Scheduler jobs** — `as_schedule_recurring_action`,
  `as_schedule_single_action`, `as_schedule_cron_action`, and
  `as_enqueue_async_action`. A queued job behaves like a cron event, so it weighs
  like one.

### Fixed

- **A cron event scheduled with arguments is no longer reported as cleaned by an
  argument-less `wp_clear_scheduled_hook()`.** That call only removes events
  registered without arguments, so the event actually survives and keeps firing —
  Sediment was crediting a cleanup that does not happen. Clearing it needs
  `wp_unschedule_hook()`, which is what the generated `uninstall.php` now emits
  for those events.
- **The `$wpdb` handle is recognised when held as a property** (`$this->wpdb`),
  not only as the global variable, so table creation and drops written that way
  are no longer missed. Recognition lives in one helper rather than three
  hand-rolled checks, and still requires the name `wpdb` — an alias under a
  different name is missed rather than guessed at.

- Cleanup detection for the new types — `as_unschedule_all_actions`,
  `as_unschedule_action`, `rmdir`, and `flush_rewrite_rules` — so a plugin that
  tidies up after itself is credited for it.

### Changed

- **A key written from several places counts as cleaned only when every write of
  it is cleaned.** A hook scheduled both with and without arguments is one key
  with two fates; the previous "any write cleaned" merge could report such a
  plugin as spotless while an event kept firing.
- **Scores are held inside the band their letter allows**, so a C with one stray
  transient can no longer outrank a B on a leaderboard.
- **Grade summaries no longer state which way a gating setting must be set.**
  Sediment sees which option decides, not the polarity of the comparison, and
  "keep my data" gates are as common as "delete my data" ones — so the wording
  names the setting and its default rather than asserting a direction.
- Every artifact type the manifest reserves is now populated by detection; the
  `creates` groups are unchanged, so consumers need no update. A finding type
  with no group now raises an error instead of vanishing from the document.
- WordPress's own directories (`uploads`, `plugins`, `themes`, …) are recognised
  as core, so they are never attributed to a plugin or offered for deletion.

### Security

- **A table name cut short by a dynamic tail is no longer claimed.** Resolving
  `"CREATE TABLE {$wpdb->prefix}logs{$suffix}"` stops mid-name, and treating the
  fragment as the table invented one the plugin never creates — which a generated
  `uninstall.php` would then drop. Such names now require proof that the name
  ended before the cut.
- `wp_clear_scheduled_hook($hook, $args)` no longer credits an argument-less
  event, since it clears only events registered with those exact arguments.
- The `$wpdb` handle is accepted only as `$wpdb`, `$this->wpdb`, or
  `self::$wpdb`, so an unrelated object's `->wpdb` cannot credit a table drop.

## [0.2.0] — 2026-07-26

Coverage expansion and the machine-readable output. The analyzer now sees the
artifact types that prefix-matching tools structurally cannot — metadata, roles,
and custom content types — and can be consumed by other tools and by CI.

### Added

- **Metadata detection** — `add_*_meta` / `update_*_meta` for posts, users, terms,
  and comments, plus `register_meta`. Because `register_meta`'s object type comes
  from its first argument rather than the function name, that argument is resolved
  and mapped; if it does not resolve to one of the four known literals, nothing is
  emitted rather than guessing which meta table is touched.
- **Roles and capabilities** — `add_role` (including the capability names in its
  literal capabilities array) and `$role->add_cap()`.
- **Custom content types** — `register_post_type` and `register_taxonomy`. This is
  the class of leftovers competitors miss entirely: uninstall an e-commerce plugin
  and its products remain as unreachable rows in `wp_posts`, often tens of
  thousands of them. Prefix matching cannot see this; source parsing can.
- **`sediment scan --json`** emits the manifest (schema `1.0`): plugin metadata
  read from the plugin header, grade and score, coverage counts with a resolution
  rate, the cleanup path, and every artifact grouped by key with its confidence,
  `cleaned` flag, and all the `sources` that write it. Unresolvable writes are
  listed under `unresolved` rather than hidden, and artifact types not yet
  detected ship as empty arrays so the schema never breaks for consumers. This is
  the contract every downstream consumer reads — CI, the Index, and the WordPress
  plugin — instead of reaching into the analyzer.
- **`sediment check --fail-on=<grade>`** exits non-zero when a plugin grades worse
  than a threshold, so a plugin author can gate their own CI on their database
  footprint the same way they gate on tests.
- `docs/manifest-schema.md` documents the manifest and the guarantees a consumer
  can rely on — every group always present, `{prefix}` never expanded, `sources`
  always an array, `cleaned` per item, and `unresolved` reported rather than
  hidden.
- Releases are now published straight from this changelog: when the top section
  carries a date instead of "unreleased", pushing it to `main` tags the commit and
  publishes the release with those notes.
- Cleanup detection for the new types: `delete_post_meta`,
  `delete_post_meta_by_key`, `delete_user_meta`, `delete_term_meta`,
  `delete_comment_meta`, `delete_metadata` (with its object type resolved), and
  `remove_role`.

### Changed

- **A post type left behind now caps the grade at D.** Orphaned content is rows in
  `wp_posts` that no longer render anywhere, which is as damaging as an orphaned
  table. The rubric in `docs/grading.md` and the README was updated to match.
- The grader weighs the new artifact types by damage: a post type like a table,
  metadata above a plain option because it multiplies per object, roles and
  capabilities because every user carries them.
- The generated `uninstall.php` removes metadata (`delete_post_meta_by_key` /
  `delete_metadata`) and roles (`remove_role`), and **deliberately never deletes
  posts or terms** — an uninstall routine must not destroy user content silently.
  Registered post types and taxonomies are listed as a comment for a human to
  decide on.

## [0.1.1] — 2026-07-22

A correctness and safety pass following a full adversarial review of the
analyzer. Every change here errs toward under-claiming rather than guessing: a
key is only reported as owned, cleaned, or safe to delete when the source
genuinely proves it.

### Fixed

- **Cross-namespace resolution.** Names are resolved to their fully-qualified
  form, so two classes or functions that share a short name in different
  namespaces no longer cross-resolve, and a same-named method in an unrelated
  class can no longer credit an uninstall callback.
- **Local-variable binding.** Variables bound by function parameters, `foreach`,
  `global`, `static`, `catch`, and list/array destructuring now resolve to
  `dynamic`. Previously a single literal assignment could claim a variable whose
  value actually varies at runtime, which could flow into a generated deletion.
- **Anonymous-class collisions.** Anonymous classes are keyed per file, closing a
  cross-file symbol leak.
- **Table SQL parsing.** Detection and cleanup share one anchored, statement-aware
  parser: `CREATE TABLE` appearing inside an INSERT value or a comment is no
  longer mistaken for a table, and every statement in a multi-statement `dbDelta`
  string is captured rather than only the first.
- **Cleanup scoping.** Credit is limited to code that actually runs on uninstall:
  only confident removals count, only inside the plugin-root `uninstall.php` (a
  top-level statement or a function it invokes) or a registered callback matched
  case-insensitively. A dead function defined in `uninstall.php` no longer credits
  cleanup, a `$wpdb` table drop now requires the `->query` method, and a
  `pattern`/`dynamic` removal never credits a specific create.
- **Never crash (M14).** A scan survives an unreadable subdirectory instead of
  aborting, and the first pass is guarded like the second.

### Added

- Roles and plugin-lifecycle options — `user_roles` / `wp_user_roles` /
  `{prefix}user_roles`, `uninstall_plugins`, `recently_activated`, and more — plus
  additional core cron hooks in the WordPress core allowlist, so a generated
  `uninstall.php` can never emit a delete for `wp_user_roles` or its peers.
- Case-insensitive uninstall-callback matching, and per-function argument names
  for removal detection.

### Changed

- The generated `uninstall.php` rebuilds the `{prefix}` token from `$wpdb->prefix`
  for options, cron, and transients (not only tables) and wherever it appears in
  a key; the plugin name in the header docblock is sanitized.
- The grader counts unique keys rather than call sites, treats unknown-autoload
  options as autoloaded, caps the score when a plugin has no uninstall routine,
  and reports low coverage instead of "creates no data" when a plugin's writes
  were merely unresolvable.
- Scanned source is escaped before it reaches the terminal report.

### Documentation

- Rewrote the README with an accurate sample of the scan output and a Limitations
  section, and documented the remaining `$wpdb`-aliasing and cron-with-arguments
  edges.

## [0.1.0] — 2026-07-22

The first public preview: a complete static analyzer for a WordPress plugin's
database footprint, from detection through grading and teardown generation. It
reads source only — no WordPress runtime, no database — and runs on PHP 8.3+.

### Added

- A two-pass analyzer with a symbol-table pass (`define()` and `const`, class
  constants, and literal properties) so a key built from a symbol in one file
  resolves even when it is used in another.
- An expression resolver covering literals, constants, class constants (`self::`,
  `Foo::`), `$this->` properties, string concatenation, string interpolation, and
  straight-line local variables. When a key is only partly known it degrades to a
  `pattern` prefix; when it cannot be known, to an honest `dynamic`.
- Detection of **options** (with the autoload flag), **custom tables** (`dbDelta`
  and `CREATE TABLE` via `$wpdb->query`, with `$wpdb->prefix` resolved to a
  `{prefix}` token), **cron events** (with recurrence), and **transients**.
- A cleanup diff that parses `uninstall.php` and `register_uninstall_hook`
  callbacks with the same engine and marks every artifact cleaned or left behind.
- Three commands — `sediment scan` (a grouped report with a resolution rate and
  cleanup summary), `sediment grade` (an A–F letter and a 0–100 weighted-damage
  score), and `sediment uninstall` (a generated, `php -l`-valid teardown covering
  only the high-confidence, non-core artifacts a plugin leaves behind).
- A WordPress core allowlist and a dedicated `core-protection` CI job asserting
  that core artifacts can never enter a deletable set.
- A test suite spanning symbol resolution, autoload capture, interpolation and
  pattern extraction, cross-file constants, the cleanup diff, grading, generation,
  and hostile-input degradation, on a PHP 8.3 / 8.4 / 8.5 matrix.

### Security

- The resolver poisons ambiguous symbols to `dynamic` rather than guessing:
  conflicting or non-literal definitions, `static::`, and constructor-supplied
  properties never resolve to a stale literal. PHP 8 named arguments resolve by
  name, and first-class callables are ignored rather than crashing a scan.

[0.7.0]: https://github.com/SNO7E-G/Sediment/releases/tag/v0.7.0
[0.6.0]: https://github.com/SNO7E-G/Sediment/releases/tag/v0.6.0
[0.5.1]: https://github.com/SNO7E-G/Sediment/releases/tag/v0.5.1
[0.5.0]: https://github.com/SNO7E-G/Sediment/releases/tag/v0.5.0
[0.4.1]: https://github.com/SNO7E-G/Sediment/releases/tag/v0.4.1
[0.4.0]: https://github.com/SNO7E-G/Sediment/releases/tag/v0.4.0
[0.3.0]: https://github.com/SNO7E-G/Sediment/releases/tag/v0.3.0
[0.2.0]: https://github.com/SNO7E-G/Sediment/releases/tag/v0.2.0
[0.1.1]: https://github.com/SNO7E-G/Sediment/releases/tag/v0.1.1
[0.1.0]: https://github.com/SNO7E-G/Sediment/releases/tag/v0.1.0
