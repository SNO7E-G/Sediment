=== Sediment ===
Contributors: sno7e
Tags: cleanup, database, uninstall, autoload, cron
Requires at least: 6.0
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 0.18.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

See what each plugin will leave in your database before you delete it, what loads on every request, and which cron events nothing listens for.

== Description ==

Deleting a plugin removes its files. It often leaves its data behind: options, database tables, cron events, user meta, custom roles. Over the years that sediment builds up, and nothing in WordPress tells you which plugin a stray row came from or whether a plugin you are about to delete will clean up after itself.

Sediment adds one screen to your admin menu. Click *Scan this site* and it reads the code of every plugin and theme you have, on your own server, premium and custom ones included. It lists your installed plugins and, for each one, what it writes to the database, which of those it removes on uninstall, and which of them are in your database right now.

* **A core sample of your site.** The header adds up what your plugins would leave behind, layer by layer: options, transients, tables, metadata, scheduled tasks, roles and types, files. One bar per plugin draws its own footprint to the same scale, so the heavy ones stand out.
* **Every item, with proof.** Open a plugin to see each option, table, cron event and meta key it stores, the file and line that stores it, whether its uninstall removes it, and whether it is in your database now, with a row count for metadata.
* **What each plugin costs on every request.** Options marked to autoload are read before WordPress does anything else. Sediment shows how much of that each plugin is responsible for, and lets you sort by it.
* **The Database view.** Your site's autoloaded total against the size at which Site Health starts to warn, the largest autoloaded options and which plugin stores each, and every scheduled event with the plugin it belongs to and whether anything on the site still listens for it.
* **Likely owners, marked as likely.** Some names never appear in any code, because a plugin puts them together while it runs. When such a name is in your database and starts the way one plugin's own names do, Sediment says whose it probably is, and why. These are kept apart from what the code proves, and out of every count and grade.
* **Right where you delete.** On the Plugins screen, each plugin you have looked up gets a line such as "Leaves 12 things behind when deleted", linking to its details.
* **A Site Health check.** Once you have looked up your plugins, Site Health lists scheduled events that nothing on the site listens for.
* **A scan that fits your host.** It works a few seconds at a time, so it does not time out, and you can leave and carry on later. When a plugin is updated, its result is marked out of date and can be scanned again.
* **The Coverage view.** Everything installed on the site, and where Sediment's answer for each comes from: a scan here or the Index.

A scan needs PHP 8.1 or newer. On older PHP, or if you would rather not wait for a scan, Sediment can look your plugins up in the [Sediment Index](https://github.com/SNO7E-G/Sediment/tree/index-data), an open (CC0) dataset made by running the same analysis over the six thousand most popular plugins on wordpress.org, and read the rest with a simpler quick scan.

What to keep in mind:

* **It is read-only.** Sediment never deletes or changes anything except its own saved results.
* **Every number is a floor.** Static analysis names most of what a plugin writes, not all of it, and the screen shows how much of each plugin the analysis could name.
* **A scan can be incomplete.** A file that needs more memory than your server allows is skipped. The screen says so, and gives that plugin no grade.
* **"Likely" means likely.** An add-on that names its data after the plugin it extends can be mistaken for that plugin, above all once the add-on is gone. Check before you remove a row on the strength of it.
* **The Index describes one pinned version of each plugin.** When yours is different, the screen says so. A scan always reads the version you have.
* **An event nothing listens for is a lead, not a verdict.** Some plugins attach their cron handler only while cron is running. Check the plugin an event belongs to before you remove it with another tool.

The analyzer is also a free, open source command-line tool that can scan any plugin, including your own, and generate an `uninstall.php` for it.

== Source code ==

Everything here is readable PHP, CSS and JavaScript; nothing is minified. The `vendor` folder holds the Sediment analyzer and [PHP-Parser](https://github.com/nikic/PHP-Parser) (BSD-3-Clause), whose namespace is changed so it cannot clash with another plugin's copy. The full source is at https://github.com/SNO7E-G/Sediment, and these two commands build this plugin from it:

`composer install`
`php bin/build-wordpress-plugin.php`

== External services ==

Scanning your site uses no service: it happens on your server and sends nothing. Looking up your plugins in the Index is optional, and is a service: the plugin asks the Sediment Index what each installed plugin stores and removes. The Index is the result of analyzing the code of the six thousand most popular plugins on wordpress.org, one data file per plugin, rebuilt as they release new versions. It runs to about 65 MB, so it cannot ship inside the plugin; it is published on GitHub instead, and the plugin fetches only the files for the plugins you have.

* **Server and address:** `https://raw.githubusercontent.com/SNO7E-G/Sediment/index-data/manifests/`, followed by the first two letters of the plugin's slug and the slug itself, such as `ak/akismet.json`.
* **Account:** none. There is no sign-up, API key or licence; the Index is public, and its source and the tool that builds it are open source at https://github.com/SNO7E-G/Sediment.
* **What comes back:** a JSON data file, which the plugin reads and displays. Nothing it downloads is ever run as code.
* **What is sent, and when:** only when an administrator clicks *Look up my plugins* (or *Look up again*) on the Sediment screen, the plugin requests one file per installed plugin from `raw.githubusercontent.com`. Each request contains that plugin's slug (its folder name, such as `akismet`) in the URL. Like any web request, it also reveals your server's IP address to GitHub. No other information about your site, its content, or its users is sent, and nothing is sent automatically, on activation, or on a schedule. The Database view and the Site Health check read only your own database and contact nothing. Scans read files on your own server and contact nothing either.
* **Service provider:** GitHub, Inc. [Terms of Service](https://docs.github.com/en/site-policy/github-terms/github-terms-of-service), [Privacy Statement](https://docs.github.com/en/site-policy/privacy-policies/github-general-privacy-statement).

== Screenshots ==

1. The Sediment screen: what your plugins would leave behind, layer by layer, and each plugin's footprint drawn to one scale.
2. One plugin opened: every item it stores, the line of code behind it, whether its uninstall removes it, and whether it is in your database now.
3. The Database view: what loads on every request and who stores it, and every scheduled event with whether anything still listens for it.
4. The Coverage view: everything installed, where Sediment's answer for each comes from, and what a scan can and cannot see.
5. A scan under way on the site itself. It can be left and carried on with later.

== Installation ==

1. Install and activate the plugin.
2. Open **Sediment** in the admin menu.
3. Click **Scan this site**. On PHP older than 8.1, click **Look up my plugins** instead.

== Frequently Asked Questions ==

= Does it delete leftover data? =

No. It shows what is there and what each plugin will leave. Deleting data that another plugin may still need is a decision for you to make, with a backup.

= Does a scan run the plugins it reads? =

No. It reads their PHP files as text and never runs, includes or changes them, and it only reads inside your plugins, must-use plugins and themes folders and the drop-ins in wp-content. A plugin does not need to be active.

= Will a scan slow my site down? =

It runs only while you have the screen open, a few seconds at a time, and only when you start it. A small plugin takes a second or two; one the size of WooCommerce can take a couple of minutes.

= My server runs PHP 7.4 or 8.0. What do I get? =

The full analyzer needs PHP 8.1, so Sediment offers the Index lookup and a quick scan instead. The quick scan only reads calls whose names are written out in the code. On the plugins the project tests itself against, it names about six in ten of the things the analyzer finds, and it never gives a grade.

= Why does the grade or list look out of date? =

The plugin was probably updated after it was read. The screen says so when that happens: click *Scan it again*. An answer from the Index describes the version the Index last read: click *Look up in the Index again* for the latest, which may still differ from yours.

= A scheduled event says nothing is listening. Is it safe to remove? =

Not necessarily. Sediment checks whether anything on the site has attached a handler to the event at the moment you view the screen. A plugin that attaches its handler only while cron runs looks the same. If the event belongs to a plugin you have deleted, it is almost certainly left over; otherwise, check with the plugin's author first.

= Who can see the screen? =

Users who can activate plugins, which on most sites means administrators.

= What does this plugin leave behind? =

Nothing. It keeps lookup results in `sediment_index_cache` and scan results in `sediment_scan_cache`, and a scan under way in `sediment_scan_job`, `sediment_scan_state` and `sediment_scan.lock` until it finishes. None of them loads on every request, and its `uninstall.php` removes them all, on every site of a network.

== Changelog ==

= 0.18.0 =
* Names in your database that no code spells out now get a likely owner, with the reason, when one plugin's own names start the same way. They are marked as likely and never counted or graded.
* An owner known only from the start of a name is now marked as likely in the Database view. Before, it was shown as certain.
* Filters inside each plugin's list: what stays, what is in your database, what is likely, and a search by name.
* The Database view names WordPress as the owner of its own options and events, and says when an owner is not known.
* A name that two plugins store is no longer credited to one of them.
* Themes, must-use plugins and single-file plugins now appear as owners in the Database view.
* Scans find the option behind each classic widget, options written with raw SQL, and options registered as settings, in the Customizer too.

= 0.17.0 =
* Scan this site: the full Sediment analyzer now runs inside the plugin, on your own server. It covers every plugin and theme you have, premium and custom ones included, and sends nothing anywhere. Needs PHP 8.1 or newer.
* What a scan finds comes with the file and line that stores it. A theme's Customizer settings have none, because WordPress itself stores them.
* Scans run a few seconds at a time, can be left and carried on with, and say so when something could not be read.
* A result is marked out of date when its plugin is updated, with a button to scan it again.
* On PHP 7.4 to 8.0, the Index lookup and the quick scan work as before.

= 0.16.2 =
* Tested with WordPress 7.2.

= 0.16.1 =
* The quick scan reads themes in every registered theme directory, not only the default one.
* A theme kept in a subfolder has its Customizer settings named correctly.
* The readme explains the Index lookup as a service: the address it calls, that no account is needed, and why the Index is not bundled.

= 0.16.0 =
* A quick scan for what the Index does not cover: premium and custom plugins, must-use plugins, drop-ins and themes, read from their code on your server.
* A new Coverage view: everything installed, where each answer comes from, the wordpress.org plugins the Index does not have yet, and how to get further with the full analyzer or by contributing.
* A calmer screen: a flat header, colour kept for what stays behind, and plainer tables.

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

= 0.18.0 =
Shows the likely owner of names no code spells out, and finds widget options. Scan your site again after updating.

= 0.17.0 =
Scans every plugin and theme on your own server, with the file and line behind each finding. Needs PHP 8.1 for scans.

= 0.16.2 =
Tested with WordPress 7.2; nothing else changes.

= 0.16.1 =
The quick scan now reads themes kept outside the default themes folder.

= 0.16.0 =
Adds a quick scan for plugins and themes the Index does not cover, and a Coverage view.

= 0.15.0 =
The screen has moved from Tools → Plugin Leftovers to its own Sediment menu item.
