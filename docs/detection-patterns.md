# Detection patterns

What Sediment looks for, and how each finding is attributed. Detection is
organized by artifact type; every finding also carries a confidence level.

## Confidence levels

| Level | Meaning | Example |
| --- | --- | --- |
| `verified` | The key is a literal string. | `add_option('mp_version', …)` |
| `resolved` | The key resolves statically from a `define()` constant, a class constant, or a literal property. | `add_option(self::PREFIX . 'settings')` |
| `pattern` | The key is partly dynamic but has a stable leading prefix, reported as `prefix*`. | `update_post_meta($id, '_mp_' . $f, …)` → `_mp_*` |
| `dynamic` | The key is only knowable at runtime. Recorded with its raw source, never treated as certain. | `update_option($key)` |

A write passed around as a first-class callable (`add_option(...)`) is recorded
as `dynamic` too: it is a real write whose key only exists at call time, so it
counts toward coverage rather than vanishing from it.

Resolution runs in two passes: first a symbol-table pass harvests `define()`
constants, class constants (including `self::class` / `Foo::class`), magic
constants (`__CLASS__`, `__METHOD__`, `__FUNCTION__`), trait members composed
into their using classes, and literal properties across the whole plugin; then
detection resolves each key against that table. This is what lets
`self::PREFIX . 'key'` become `mp_key` instead of falling to `dynamic`. A key built with
`sprintf()` resolves the same way, as far as its format and arguments are
written out: `sprintf('%scache_%d', self::PREFIX, 3)` is `mp_cache_3`, and a
runtime argument ends the key in a pattern.

## Artifacts

### Options

`add_option`, `update_option`, `add_site_option`, `update_site_option`, and the
multisite `add_network_option` / `update_network_option` — whose key is the
second argument, after the network id. `add_blog_option` / `update_blog_option`
write one site's options on a network, key after the blog id, and autoload the
way `add_option` / `update_option` do. The autoload flag is captured where it
applies (`add_option` arg 4, `update_option` arg 3); site and network options are
never autoloaded.

Two autoload subtleties are read deliberately:

- `update_option`'s autoload argument only takes effect when the option does
  not exist yet — for an existing row WordPress leaves autoload unchanged. An
  absent or runtime-value flag is therefore recorded as `unknown`, never
  guessed toward yes or no, and `unknown` is graded as if autoloaded (the safe
  direction).
- Since WordPress 6.6 the flag also accepts `'auto'`, `'auto-on'`, and
  `'auto-off'` alongside `'yes'`/`true` and `'no'`/`false`; every accepted form
  is mapped to its meaning.

A row inserted straight into the options table with `$wpdb->insert()` or
`$wpdb->replace()` is an option too, named by the `option_name` column of the
data array and autoloaded per its `autoload` column (the column defaults to
`yes`). Action Scheduler takes its locks this way. The same goes for raw SQL:
`$wpdb->query()` with an `INSERT` or `REPLACE` into `$wpdb->options` that lists
its columns, each row read through the `prepare()` placeholder its name comes
from.

A class that extends `WP_Widget` creates the option `widget_<id base>`, from the
first argument it gives `WP_Widget`'s constructor, lowercased as WordPress does,
or from the class name when that is empty. WordPress writes the row, autoloaded,
as soon as the widget is registered.

`register_setting` is intentionally *not* treated as a create: it registers a
setting with the Settings API but does not itself write an option row, so
counting it would manufacture false positives. The name is noted apart from the
findings, as is that of a Customizer setting with `'type' => 'option'`, and the
WordPress plugin uses both to tell whose a stored row is.

### Tables

`dbDelta()` (a single SQL string or an array of them), WordPress's own
`maybe_create_table($table_name, $sql)`, which names its table outright, and
direct `CREATE TABLE` via `$wpdb->query()`. The SQL string is
resolved first — `$wpdb->prefix` and `$wpdb->base_prefix` become the `{prefix}`
token, and SQL assigned to a local variable is followed — then the table name is
read from the resolved string with a single regex. The `{prefix}` token is kept
verbatim (never a hardcoded `wp_`) so the finding stays correct on custom-prefix
sites.

Installers often build their schema in a helper and pass the result on —
WooCommerce's `dbDelta(self::get_schema())` — so the call's own argument names
nothing. In a file that runs `dbDelta()` or `$wpdb->query()`, every
interpolated string holding a `CREATE TABLE {$wpdb->prefix}name` statement
also names a table, even with a runtime collation between statements. A name
that touches an unresolved piece is never taken, and only names under the
WordPress prefix count, so a backup tool writing `CREATE` statements into a
dump file is not mistaken for an installer.

### Cron

`wp_schedule_event` (recurring, with a recurrence such as `daily`) and
`wp_schedule_single_event` (one-off). The finding is keyed by the hook name.

### Transients

`set_transient` and `set_site_transient`, keyed by the transient name. Each
transient is stored by WordPress as two option rows — `_transient_{key}` and
`_transient_timeout_{key}` (site variants use the `_site_transient_` prefix).
Sediment records the canonical transient name; the twin rows are materialized
later, by the uninstall generator.

One WordPress detail matters for reading (not deleting): when the expiration is
`0` — "never expires" — core writes *no* timeout row at all, only the value row.
The generator's `delete_transient()` removes both forms regardless, so cleanup
needs no branching; but anyone comparing a runtime snapshot against Sediment's
output should expect one row, not two, for non-expiring transients.

## Cleanup

The cleanup path is parsed with the same engine. Removal calls — `delete_option`,
`delete_site_option`, `delete_transient`, `delete_site_transient`,
`wp_clear_scheduled_hook`, `wp_unschedule_hook`, `wp_unschedule_event`, and
`DROP TABLE` via `$wpdb->query()` (every table in a `DROP TABLE a, b` list),
`delete_blog_option`, `delete_user_option` (inside a loop, since it removes one
user's row), `remove_cap` on a role or on `WP_Roles`, `rmdir()` and
`$wp_filesystem->rmdir()` on a directory, and `$wpdb->delete()` on the options
or a meta table when its WHERE names only the key column — are matched against
the creates they mirror, and every created artifact carries a `cleaned` flag.

A removal only counts when it actually runs on uninstall: inside `uninstall.php`,
inside a file `uninstall.php` requires (transitively — a teardown is often split
across files, and top-level code in those files runs just the same), inside a
function or method registered via `register_uninstall_hook`, or in anything
those call, however many hops down. Calls are followed when their target can be
named: a function, `Class::method()`, `self::`/`static::`, `$this->method()`, and
`(new Class)->method()`. A call on any other object is not followed, which can
only under-credit. A `delete_option()` called during normal operation does not
credit cleanup. Matching is by exact key within an artifact type; a
partly-dynamic (`pattern`) key is reported as not cleaned rather than guessed.

**Deactivation.** WordPress deletes only inactive plugins, so a
`register_deactivation_hook` callback (a function, method, or closure) always
runs before uninstall. Removals reached from one are credited for the state
that is routinely cleared there: cron events, Action Scheduler jobs, transients,
and rewrite rules. Options, tables, and content deleted on deactivation are not
credited. Deleting them destroys data on a plain deactivate, and that is often
gated on a setting Sediment does not read for deactivation.

**Bulk deletes.** `$wpdb->query("DELETE FROM {$wpdb->options} WHERE option_name
LIKE 'acme\_%'")` credits every option whose key the pattern matches. The same
applies to `sitemeta` and the four meta tables, and to the `$wpdb->prepare()` +
`$wpdb->esc_like()` form. A transient is matched through its `_transient_` row
in the options table, and a site transient through its `_site_transient_` row
in `sitemeta`. Only a WHERE made purely of `LIKE`/`=` terms on the key column,
joined by `OR`, is read: an `AND` or any other condition could narrow the
delete, so it credits nothing.

**Scope.** On multisite, `update_option()` writes the current site's options
table and `update_site_option()` writes the network's `sitemeta` table, so a
removal is credited only in its own scope. `delete_site_option()`,
`delete_network_option()`, `delete_site_transient()`, and a bulk delete on
`sitemeta` clear network writes; `delete_option()`, `delete_transient()`, and a
bulk delete on the options table clear per-site ones. On a single site the two
share a table, but a removal that is right only there is not credited.

**Loops over literal arrays.** `foreach (['acme_a', 'acme_b'] as $key)` binds the
loop variable to each element, on both the create and the remove side. The array
can also be a local variable holding such a literal, and `foreach ($defaults as
$key => $value)` binds the string keys. After the loop the variable is unknown
again.

Naming the key is not always enough. A cron event scheduled *with arguments* is
not removed by an argument-less `wp_clear_scheduled_hook()` — that call only
clears events registered without arguments — so such an event is reported as not
cleaned unless `wp_unschedule_hook()` is used, which clears every event for the
hook. The mirror also holds: a `wp_clear_scheduled_hook($hook, $args)` clears
only events registered with those arguments, so it does not credit an
argument-less one.

Removals are also read for the newer types: `as_unschedule_all_actions` and
`as_unschedule_action` for Action Scheduler, `rmdir` for directories, and
`flush_rewrite_rules`, which rebuilds the routing table and so clears every rule
the plugin registered.

**Conditional cleanup.** When the uninstall path is gated on a stored setting,
the cleanup is recorded as conditional along with the gating option and its
default. Four shapes are recognised: an `if` that bails out early, one that wraps
the removals, one that calls a function which performs them, and one written as
an `elseif`. The option may be read in the condition itself or into a variable
the condition tests.

A plugin's own settings layer counts too (`if (!Settings::get('remove_data'))
return;`, `if ($options['delete_on_uninstall'])`), but only when the condition
names a data-removal setting: words such as *delete*, *remove*, *keep*, or
*preserve*, next to *data*, *settings*, *tables*, or *uninstall*. An
`if (is_multisite())` around the removals, or a `function_exists()` check, is
never a gate.

An `if` that reads an option without gating cleanup is not a condition, and a
`return` inside a closure is not a bail-out. Sediment reports *which* setting
decides, never which way it must be set — "keep my data" gates are as common as
"delete my data" ones, and the comparison itself is not evaluated.

### Metadata

`add_*_meta` and `update_*_meta` for posts, users, terms, and comments, keyed by
the meta key.

`add_user_option` / `update_user_option` are user meta too, keyed the way
WordPress stores them: `{prefix}<name>` per site, or the bare name when the
`$is_global` argument is `true`. When `$is_global` cannot be read, the key is
reported as unresolved.

`register_meta` and the generic `add_metadata` / `update_metadata` are also read.
Their object type comes from an argument rather than from the function name, so
that argument is resolved and mapped to one of `post`, `user`, `term`, or
`comment`. If it does not resolve to one of those four, nothing is emitted —
guessing which meta table a call touches would be worse than missing it.

### Roles, capabilities, and content types

`add_role` (including the capability names in its literal capabilities array),
`$role->add_cap()` and the `WP_Roles` form `wp_roles()->add_cap($role, $cap)`,
`register_post_type`, and `register_taxonomy`. WordPress's own roles,
capabilities, post types, and taxonomies are reported under `modifies_core`,
never as the plugin's.

Content types matter more than their row count suggests. Uninstall a plugin that
registered one and its posts remain in `wp_posts` with no UI that renders them —
often tens of thousands of rows. Prefix matching cannot detect this at all, which
is why an orphaned post type caps a plugin's grade at D.

Sediment reports registered content but **never generates code to delete it**.
Removing posts or terms destroys user data, and that decision belongs to a human.

### Directories, rewrite rules, and Action Scheduler

`wp_mkdir_p`, `mkdir`, and the WP_Filesystem abstraction's
`$wp_filesystem->mkdir()` for directories, with `WP_CONTENT_DIR`,
`WP_PLUGIN_DIR`, and `ABSPATH` rewritten to `{content_dir}`, `{plugin_dir}`, and
`{abspath}` — the same portability trick as `{prefix}`, so a finding is not tied
to one install's layout. The uploads directory is a root too:
`wp_upload_dir()['basedir']`, or `$u['basedir']` after `$u = wp_upload_dir()`,
becomes `{uploads}`. A path that is only a root, with nothing under it, is
skipped.

`add_rewrite_rule`, `add_rewrite_endpoint`, and `add_rewrite_tag` for routing.
`as_schedule_recurring_action`, `as_schedule_single_action`,
`as_schedule_cron_action`, and `as_enqueue_async_action` for Action Scheduler,
the queue library many larger plugins use instead of WP-Cron.

### Drop-ins and must-use plugins

`file_put_contents()`, `copy()` (its destination), and
`$wp_filesystem->put_contents()`, classified by where the path lands:

- A file written into the wp-content root under one of the names WordPress
  itself loads — `advanced-cache.php`, `object-cache.php`, `db.php`,
  `sunrise.php`, `db-error.php`, `install.php`, `maintenance.php`,
  `php-error.php`, `fatal-error-handler.php`, and the multisite status pages
  `blog-deleted.php`, `blog-inactive.php`, `blog-suspended.php` — is a
  **drop-in**. WordPress includes these whether or not their author still
  exists, so a leftover one can slow or break an entire site. The same name in
  a subdirectory (`wp-content/cache/db.php`) is an ordinary file.
- A `.php` file written directly into `mu-plugins/` is a **must-use plugin**:
  it runs before normal plugins load and is not manageable from the Plugins
  screen, surviving until someone deletes it by hand. WordPress loads only the
  top-level files there, so one in a subdirectory is not reported.

Both weigh like tables for the grade and cap it at D, because both keep
executing after the plugin is gone. Both are also safe for the uninstall
generator to remove — they are code the plugin installed, not user data — so
generated teardowns emit `wp_delete_file()` with the root rebuilt from its
constant (`WP_CONTENT_DIR`, `WPMU_PLUGIN_DIR`).

Only exact targets are recorded. The name is the artifact here, so a partly
dynamic path such as `{content_dir}/cache_*.php` cannot be honestly attributed
and is left to coverage instead. Ordinary files under wp-content that WordPress
does not load are not footprint in this sense and are not reported.

Removals are read symmetrically — `unlink()`, `wp_delete_file()`, and
`$wp_filesystem->delete()` on a rooted path — so cleanup credit works the same
way as every other type.

## Not yet detected

Theme mods, `wp-config.php` / `.htaccess` edits, a raw `INSERT` that does not list
its columns, and widgets built on a plugin's own base widget class. See [limitations](limitations.md). A file
write whose path is only knowable at run time — wp-super-cache builds its
`advanced-cache.php` path into a global before `fopen()`-ing it — is also out of
reach today.
