=== Sediment ===
Contributors: sno7e
Tags: cleanup, database, uninstall, autoload, cron
Requires at least: 6.0
Tested up to: 7.1
Requires PHP: 7.4
Stable tag: 0.15.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

See what each plugin will leave in your database before you delete it, what loads on every request, and which cron events nothing listens for.

== Description ==

Deleting a plugin removes its files. It often leaves its data behind: options, database tables, cron events, user meta, custom roles. Over the years that sediment builds up, and nothing in WordPress tells you which plugin a stray row came from or whether a plugin you are about to delete will clean up after itself.

Sediment adds one screen to your admin menu. It lists your installed plugins and, for each one, what it writes to the database, which of those it removes on uninstall, and which of them are in your database right now.

* **A core sample of your site.** The header adds up what your plugins would leave behind, layer by layer: options, transients, tables, metadata, scheduled tasks, roles and types, files. One bar per plugin draws its own footprint to the same scale, so the heavy ones stand out.
* **Every item, by name.** Open a plugin to see each option, table, cron event and meta key it stores, whether its uninstall removes it, and whether it is in your database now, with a row count for metadata.
* **What each plugin costs on every request.** Options marked to autoload are read before WordPress does anything else. Sediment shows how much of that each plugin is responsible for, and lets you sort by it.
* **The Database view.** Your site's autoloaded total against the size at which Site Health starts to warn, the largest autoloaded options and which plugin stores each, and every scheduled event with the plugin it belongs to and whether anything on the site still listens for it.
* **Right where you delete.** On the Plugins screen, each plugin you have looked up gets a line such as "Leaves 12 things behind when deleted", linking to its details.
* **A Site Health check.** Once you have looked up your plugins, Site Health lists scheduled events that nothing on the site listens for.

The answers come from the [Sediment Index](https://github.com/SNO7E-G/Sediment/tree/index-data), an open (CC0) dataset produced by statically analysing the source code of the six thousand most popular plugins on wordpress.org. Each finding in the Index points at the line of code that writes it.

What to keep in mind:

* **It is read-only.** Sediment never deletes or changes anything except its own saved lookup results.
* **Every number is a floor.** Static analysis names most of what a plugin writes, not all of it, and the screen shows how much of each plugin the analysis could name.
* **Versions can differ.** The Index describes one pinned version of each plugin. When yours is different, the screen says so.
* **Not every plugin is covered.** Premium, custom, and less widely used plugins are not in the Index, and the screen says so rather than showing them as clean.
* **An event nothing listens for is a lead, not a verdict.** Some plugins attach their cron handler only while cron is running. Check the plugin an event belongs to before you remove it with another tool.

The analyzer behind the Index is a command-line tool, also free and open source, that can scan any plugin, including your own, and generate an `uninstall.php` for it.

== External services ==

This plugin reads the Sediment Index, which is published on GitHub.

* **What is sent, and when:** only when an administrator clicks *Look up my plugins* (or *Look up again*) on the Sediment screen, the plugin requests one file per installed plugin from `raw.githubusercontent.com`. Each request contains that plugin's slug (its folder name, such as `akismet`) in the URL. Like any web request, it also reveals your server's IP address to GitHub. No other information about your site, its content, or its users is sent, and nothing is sent automatically, on activation, or on a schedule. The Database view and the Site Health check read only your own database and contact nothing.
* **Service provider:** GitHub, Inc. [Terms of Service](https://docs.github.com/en/site-policy/github-terms/github-terms-of-service), [Privacy Statement](https://docs.github.com/en/site-policy/privacy-policies/github-general-privacy-statement).

== Screenshots ==

1. The Sediment screen: what your plugins would leave behind, layer by layer, and each plugin's footprint drawn to one scale.
2. One plugin opened: every item it stores, whether its uninstall removes it, and whether it is in your database now.
3. The Database view: what loads on every request and who stores it, and every scheduled event with whether anything still listens for it.
4. Before the first lookup, with what pressing the button sends.

== Installation ==

1. Install and activate the plugin.
2. Open **Sediment** in the admin menu.
3. Click **Look up my plugins**.

== Frequently Asked Questions ==

= Does it delete leftover data? =

No. It shows what is there and what each plugin will leave. Deleting data that another plugin may still need is a decision for you to make, with a backup.

= Why does a plugin I use say "Not in the Index"? =

The Index covers the most popular free plugins on wordpress.org, about six thousand of them. Premium, custom, and less widely used plugins are not in it.

= Why does the grade or list look out of date? =

The Index is rebuilt periodically from pinned versions. When the version it describes differs from yours, the screen tells you. Click *Look up again* to fetch the latest published data.

= A scheduled event says nothing is listening. Is it safe to remove? =

Not necessarily. Sediment checks whether anything on the site has attached a handler to the event at the moment you view the screen. A plugin that attaches its handler only while cron runs looks the same. If the event belongs to a plugin you have deleted, it is almost certainly left over; otherwise, check with the plugin's author first.

= Who can see the screen? =

Users who can activate plugins, which on most sites means administrators.

= What does this plugin leave behind? =

One option, `sediment_index_cache`, which holds the lookup results. Its `uninstall.php` removes it, on every site of a network.

== Changelog ==

= 0.15.0 =
* Sediment has its own place in the admin menu, replacing Tools → Plugin Leftovers, and a new look built around a dark header and a core sample of the site.
* New Database view: the autoloaded total against Site Health's threshold, the largest autoloaded options and who stores them, and every scheduled event with its plugin and whether anything listens for it.
* Each plugin now shows how much it adds to every request, and the list can be sorted by it.
* Transients, cron events and metadata are now checked against your database, not only options and tables.
* A Site Health check for scheduled events nothing listens for.

= 0.14.1 =
* A redesigned screen: a core sample of the whole site, a layered bar per plugin, sorting and filtering, and items grouped with what stays listed first.
* The Plugins screen notes what each looked-up plugin leaves behind when deleted.
* Long plugin lists are looked up over several runs instead of timing out, and the screen says how many are left.

= 0.14.0 =
* First release: the Tools → Plugin Leftovers screen, backed by the Sediment Index.

== Upgrade Notice ==

= 0.15.0 =
The screen has moved from Tools → Plugin Leftovers to its own Sediment menu item.
