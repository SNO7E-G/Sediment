# Limitations

Publishing its own blind spots is the most credibility-building thing an audit
tool can do, and it pre-empts the first issue anyone would file. Here is what
Sediment cannot do, and why.

## Why this is still 0.x

The analyzer is feature-complete — every detection, the cleanup diff, grading,
the manifest, and the generator all work — but two things keep the version
below 1.0:

- **Few real plugins have been verified by hand.** Ten pinned plugins are
  scanned on every pull request and every push to `main`, and must match their recorded manifests exactly, which
  catches any change in what Sediment says about them. It does not prove that
  what it says is complete; see [`corpus.md`](corpus.md) for what was checked
  by hand.
- **The original 80% resolution target does not survive contact with large
  plugins.** Measured: ~62% on Yoast SEO, because much of what big plugins write
  is keyed by a method call or a parameter. The number is reported honestly on
  every scan rather than tuned, and the target itself needs revising with
  evidence rather than the tool being bent to meet it.

Neither affects the safety of what Sediment *does* report — under-claiming is the
invariant throughout — but they are the difference between "works" and "proven",
and 1.0 should mean the latter.

What *is* proven: a generated `uninstall.php` has been run against a real
WordPress database and removes exactly the plugin's own data — including the
timeout row a transient quietly writes alongside itself — while leaving every
core option and table standing. That check runs in CI on every push, against a
fresh WordPress and MySQL.

## Static analysis cannot see runtime values

A key assembled entirely at runtime — `update_option($key)` where `$key` comes
from a function argument or user input — is genuinely unknowable from source.
Sediment reports these as `dynamic`, preserves the raw expression, and never
guesses. The scan's resolution rate tells you how much of a plugin fell into
this bucket, so the coverage is honest rather than hidden.

## What is not resolved yet (these fall to `dynamic`, which is always safe)

Sediment errs toward `dynamic` whenever it cannot be certain — under-claiming a
key can never cause a wrong deletion, while over-claiming can. The following are
known cases it does not yet resolve, and reports honestly instead of guessing:

- **Members reached through a subclass that redefines them.** A constant or
  property declared on a base class resolves for subclasses that do not redefine
  it, and `static::` resolves when no subclass redefines it — but when one does,
  the value depends on the object at runtime, so it stays `dynamic`.
- **Constants in enums and interfaces, and `self::` inside a trait's own
  body.** A trait's constants do resolve through a class that uses the trait.
- **`define()` / `const` values built from concatenation or other constants**, and
  keys built with function calls other than `sprintf()`. A `sprintf()` key
  resolves as far as its format and arguments are written out: `%s` and
  numbered `%1$s` take the argument, `%d` only an integer literal, and any
  other conversion ends the key in a `pattern`.
- **Promoted constructor properties, and any property set from a constructor
  argument** — the value comes from the caller, so it is treated as dynamic.
- **Fully runtime keys** — anything assembled from a variable, request input, or a
  method's return value.

Where a key has a stable leading literal (`'mp_' . $x`), it is reported as a
`pattern` (`mp_*`) rather than lost entirely.

## What is not detected yet

Theme mods (`set_theme_mod`), site meta on multisite, and `wp-config.php` /
`.htaccess` edits. A theme mod lives in the active theme's own row, so there is
no row of the plugin's to report.

Some cases are only partly covered:

- **Widgets** are read from classes that extend `WP_Widget` directly. A plugin
  with its own base widget class, like WooCommerce, sets each id somewhere else,
  and that write is reported as `dynamic`. A widget class counts even if nothing
  in the plugin registers it, as any other write counts without proof that it
  runs, so check a generated `uninstall.php` for widgets the plugin ships unused.
- **Raw SQL** is read from `INSERT` and `REPLACE` statements that list their
  columns. `INSERT … SELECT` and `INSERT … SET` are not.
- **Registered settings** (`register_setting()`, and Customizer settings with
  `'type' => 'option'`) are noted but not reported as created: the row exists
  only once somebody saves the form.

Some things are detected but deliberately never written into a generated
`uninstall.php`: **post types and taxonomies**, because deleting posts or terms
destroys user content; **directories**, because removing one can take user
uploads with it; **rewrite rules**, because flushing routing is the site's call;
and **capabilities granted via `$role->add_cap()`**, because Sediment does not
track which role received them. All are reported so a human can decide.

## Scope of a scan

- Every PHP file in the plugin directory is scanned. `require`/`include` of
  literal paths is followed only to decide which files' top-level code runs on
  uninstall.
- Bundled dependencies (`vendor/`, `node_modules/`) and test directories are
  excluded by design, so a plugin is never blamed for code it did not author.

## Inside WordPress

- The WordPress plugin runs this same analyzer, on PHP 8.1 or newer. Older sites
  get the Index and a quick scan, which follows no constants or helper functions
  and never gives a grade.
- A site scan has to fit the memory PHP is allowed there. A file that does not
  fit is skipped, the result is marked incomplete, and no grade is given. 256 MB,
  what WordPress asks for in the admin, is enough for WooCommerce.
- It reads code, not the site: it does not know which features of a plugin are
  switched on, so an item it lists may not be in your database. The screen shows
  which ones are.
- **A likely owner is an inference.** A stored name that no code spells out is
  matched by the words it starts with. An add-on often names its data after the
  plugin it extends, so `woocommerce_…` rows left by a deleted add-on may be
  credited to WooCommerce. Names are compared in whole words, so Wordfence's
  `wfconfig` tables, which have no separator, get no owner this way. Likely names
  are never counted, graded, or passed to the generated `uninstall.php`. Only
  options, tables and scheduled events are matched, and only the first 20,000
  option names of a site.
- Themes, must-use plugins and drop-ins have no uninstall routine in WordPress,
  so what they store is listed without a grade.

## Database and cleanup edges

Names are resolved to their fully-qualified form, so two classes or functions
that share a short name across namespaces no longer collide. A few edges remain,
and all err toward *not* crediting cleanup or resolution:

- **`$wpdb` is recognized by name, in three shapes only:** `$wpdb`,
  `$this->wpdb`, and `self::$wpdb`. An alias under a different name
  (`$db = $wpdb;`) or reached through another object is missed rather than
  assumed, because accepting it would let an unrelated `->query()` credit a table
  drop that never happens. `base_prefix` is treated the same as `prefix`, which
  differs on a multisite subsite.
- **A table name cut short by a dynamic tail is not reported at all.**
  `"CREATE TABLE {$wpdb->prefix}logs{$suffix}"` resolves only as far as
  `{prefix}logs`, which is not the real name, so nothing is claimed.
- **`pattern` keys are never matched during the cleanup diff** — a partly-dynamic
  create is reported as *not cleaned* rather than guessed as removed.
- **Conditional cleanup is detected structurally, not semantically.** Sediment
  sees that an `if` gates the uninstall path and which option it reads; it does
  not evaluate the comparison, so it reports which setting decides but never
  which way it must be set. A gate that can never actually be false is still
  reported as conditional.
- **Directories and rewrite rules are reported but never removed** by the
  generated `uninstall.php`. Deleting a directory can destroy user uploads, and
  flushing rewrite rules on uninstall is the site's decision, not a plugin's.
- **Site and network scope are kept apart, even on a single site.**
  `delete_site_option('x')` does not credit `update_option('x')`, although on a
  single site both name the same row, because on a network they do not. A
  plugin that only ever runs single-site and mixes the two is reported as not
  cleaning up.
- **The generated multisite teardown is tested with stand-ins.** The live
  WordPress check runs a single-site install. The per-site loop (`get_sites()`,
  `switch_to_blog()`) is exercised against recorded calls, not a real network.
