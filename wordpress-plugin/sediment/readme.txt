=== Sediment ===
Contributors: SNO7E-G
Tags: cleanup, database, uninstall, leftovers, options
Requires at least: 6.0
Tested up to: 7.1
Requires PHP: 7.4
Stable tag: 0.14.1
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

See what each plugin will leave in your database after you delete it, before you delete it.

== Description ==

Deleting a plugin removes its files. It often leaves its data behind: options, database tables, cron events, user meta, custom roles. Over the years that sediment builds up, and nothing in WordPress tells you which plugin a stray row came from or whether a plugin you are about to delete will clean up after itself.

Sediment adds a screen under **Tools → Plugin Leftovers** that lists your installed plugins and, for each one, what it writes to the database, which of those it removes on uninstall, and which of its options and tables are in your database right now.

* **A core sample of your site.** One bar per plugin shows what it leaves behind, layer by layer (options, transients, tables, metadata, scheduled tasks, roles and types, files), all drawn to the same scale so the heavy ones stand out.
* **Every item, by name.** Open a plugin to see each option, table, cron event and meta key it stores, whether its uninstall removes it, and whether it is in your database now.
* **Right where you delete.** On the Plugins screen, each plugin you have looked up gets a line such as "Leaves 12 things behind when deleted", linking to its details.
* **Sort and filter.** Put the biggest footprints or the inactive plugins first, the ones you are most likely to remove.

The answers come from the [Sediment Index](https://github.com/SNO7E-G/Sediment/tree/index-data), an open (CC0) dataset produced by statically analysing the source code of the most popular plugins on wordpress.org. Each finding in the Index points at the line of code that writes it.

What to keep in mind:

* **It is read-only.** Sediment never deletes or changes anything except its own saved lookup results.
* **Every number is a floor.** Static analysis names most of what a plugin writes, not all of it, and the screen shows how much of each plugin the analysis could name.
* **Versions can differ.** The Index describes one pinned version of each plugin. When yours is different, the screen says so.
* **Not every plugin is covered.** Premium, custom, and less widely used plugins are not in the Index, and the screen says so rather than showing them as clean.

The analyzer behind the Index is a command-line tool, also free and open source, that can scan any plugin, including your own, and generate an `uninstall.php` for it.

== External services ==

This plugin reads the Sediment Index, which is published on GitHub.

* **What is sent, and when:** only when an administrator clicks *Look up my plugins* on the Tools → Plugin Leftovers screen, the plugin requests one file per installed plugin from `raw.githubusercontent.com`. Each request contains that plugin's slug (its folder name, such as `akismet`) in the URL. Like any web request, it also reveals your server's IP address to GitHub. No other information about your site, its content, or its users is sent, and nothing is sent automatically, on activation, or on a schedule.
* **Service provider:** GitHub, Inc. [Terms of Service](https://docs.github.com/en/site-policy/github-terms/github-terms-of-service), [Privacy Statement](https://docs.github.com/en/site-policy/privacy-policies/github-general-privacy-statement).

== Screenshots ==

1. Tools → Plugin Leftovers: the site's core sample, and each plugin's footprint drawn to one scale.
2. One plugin opened: every item it stores, whether its uninstall removes it, and whether it is in your database now.
3. Before the first lookup, with what pressing the button sends.

== Installation ==

1. Install and activate the plugin.
2. Go to **Tools → Plugin Leftovers**.
3. Click **Look up my plugins**.

== Frequently Asked Questions ==

= Does it delete leftover data? =

No. It shows what is there and what each plugin will leave. Deleting data that another plugin may still need is a decision for you to make, with a backup.

= Why does a plugin I use say "Not in the Index"? =

The Index covers the most popular free plugins on wordpress.org, about six thousand of them. Premium, custom, and less widely used plugins are not in it.

= Why does the grade or list look out of date? =

The Index is rebuilt periodically from pinned versions. When the version it describes differs from yours, the screen tells you. Click *Look up again* to fetch the latest published data.

= What does this plugin leave behind? =

One option, `sediment_index_cache`, which holds the lookup results. Its `uninstall.php` removes it, on every site of a network.

== Changelog ==

= 0.14.1 =
* A redesigned screen: a core sample of the whole site, a layered bar per plugin, sorting and filtering, and items grouped with what stays listed first.
* The Plugins screen notes what each looked-up plugin leaves behind when deleted.
* Long plugin lists are looked up over several runs instead of timing out, and the screen says how many are left.

= 0.14.0 =
* First release: the Tools → Plugin Leftovers screen, backed by the Sediment Index.
