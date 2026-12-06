# The Index

What 6,000 of the most popular WordPress plugins leave behind in your database,
plugin by plugin, with source lines behind every claim. This is the dataset
the project has been building toward since 0.1 — the thing that turns a stray
`smk_last_sync_ts` row into "that belongs to a plugin you removed years ago".

The dataset lives on the
[**`index-data`**](https://github.com/SNO7E-G/Sediment/tree/index-data)
branch, dedicated to the public domain under CC0: one manifest per plugin, a
reverse lookup from every artifact key to the plugins that create it,
aggregate statistics, the QA report the dataset had to pass, and the
provenance — pinned version and archive sha256 — of every plugin scanned.

## The run

The current dataset was built on 2026-12-06 with Sediment 0.14.0: ten CI
runners fetched and scanned the pinned plugins in **13 minutes 18 seconds**,
wall clock, end to end — including publishing the dataset. Anyone can
reproduce it: dispatch the Index workflow (or push the `index-run` branch),
and the same pinned list produces the same dataset.

The list was first pinned on 2026-08-16 from the top 5,000 plugins by
popularity. wordpress.org does not keep every old archive, so before this run
the pins were refreshed to the versions it serves today with
`scripts/index-repin.php`, and the 124 plugins it has closed since were
dropped. For this run the list was then grown to 6,000 with
`index-repin.php --grow-to=6000`, which adds the most popular plugins not
already pinned. The set is therefore the August list, less closed plugins,
plus the next 1,125 by popularity; the December 5 figures, kept in this
page's history, describe 4,874 of them and are not directly comparable.

| | |
|---|---|
| Plugins pinned | 6,000 distinct slugs |
| Manifests published | **5,997** |
| Could not be fetched | 3 (`cf7-skins-innozilla`, `comments-form-star-rating`, `seo-slider` — the archive wordpress.org serves does not carry the version it lists, and was refused) |
| Lost to scan failures | **0** |
| QA violations — core artifacts attributed, schema strays, unreadable or unscanned manifests | **0 of 5,997** |
| Pooled resolution | 77.6% of 202,991 write calls |

The QA line is the release gate the roadmap demanded: **"zero WordPress core
artifacts" is asserted across every published manifest**, checked by
`sediment index` at build time rather than trusted from the analyzer, and a
violating dataset cannot be built at all.

## What 6,000 plugins leave behind

Static analysis, so every number is a floor: what could not be read can only
add to a footprint, and each manifest's `coverage` says how much of that
plugin's source stood behind its entry.

| | |
|---|---|
| Attributed artifacts | 96,959 |
| Removed on uninstall (or, for scheduled state, on deactivation) | 13,598 — **14.0%** |
| Left behind | **83,361** |
| — of which autoloaded options (loaded on every request, forever) | 4,859 |
| — cron events that keep firing a missing hook | 2,793 |
| — custom tables | 668 |
| — custom post types, orphaning their content | 1,565 |
| Plugins with any uninstall path at all | 2,402 of 5,997 (40%) |
| Plugins whose cleanup is gated on a setting | 434 |

| Grade | Plugins | Share |
|---|---|---|
| A | 1,583 | 26.4% |
| B | 33 | 0.6% |
| C | 207 | 3.5% |
| D | 1,638 | 27.3% |
| F | 2,536 | 42.3% |

Readings worth naming plainly:

- **Only 366 of 5,997 plugins — 6.1% — remove everything they create.** The
  other 1,250 A and B grades create no confidently-attributed persistent data
  in the first place: an honest grade, but a different achievement.
- **2,541 plugins — over 42% — create data and ship no uninstall routine at
  all.**
- **Removed on uninstall rose from 5.3% in August to 14.0% now** — mostly not
  because plugins changed, but because 0.11 started crediting cleanup real
  plugins do: cron events cleared on deactivation, bulk `DELETE … LIKE`
  queries, and teardowns reached through helper calls. The August figure
  understated what plugins clean up.
- **Conditional cleanup is far more common than first measured** (434
  plugins, up from 191 in August): 0.11 began recognising gates read through a plugin's own
  settings layer or a `wp-config.php` constant, not only `get_option()`.
- The single heaviest footprint in the set is still not a household name:
  `wp-compress-image-optimizer` leaves 839 attributed artifacts behind,
  ahead of `wp-easycart` (582) and `chatbot` (561). Of the household names,
  Jetpack leaves 439 and WooCommerce 284, and those two at least ship cleanup
  for part of what they create.

The August 2026 run (Sediment 0.9, 4,995 manifests) is replaced on the
`index-data` branch; its figures stay in the git history of this page.
## Reading the dataset

- `manifests/<first two letters>/<slug>.json` — the frozen 2.0 schema. Since
  0.14 manifests are filed by the first two characters of the slug
  (`manifests/ak/akismet.json`), because GitHub lists at most 1,000 entries
  in a directory and the flat folder hid most of the dataset in the browser.
  Raw URLs follow the same rule.
  ([`schema/manifest.schema.json`](../schema/manifest.schema.json),
  commentary in [manifest-schema.md](manifest-schema.md)). Filter on
  `confidence`; only `verified` and `resolved` are safe to act on.
- `reverse-lookup.json` — `"type:key"` to the sorted slugs that create it.
  Keys use the documented placeholder tokens (`{prefix}` and friends), never
  expanded values.
- `provenance.json` — version and archive sha256 per plugin;
  `fetch-failures.json` names what the run could not obtain, because a
  dataset that hides its holes overstates itself.

Every scan failure is recorded with its reason in the per-shard batch
reports kept as run artifacts. This run has none: since 0.13.1 a scan skips
a single file too large for the memory left — TCPDF's font tables, for
instance — instead of losing the whole plugin.

## Against the smaller corpora

Pooled resolution: 78% on the ten-plugin golden corpus, 75.2% on the
top-500 pilot, **77.6%** here — three measurements, one story: the corpus is
representative, and the ">80% pooled" target from the MVP remains unmet for
the reasons [corpus.md](corpus.md) records. The [pilot](pilot.md) remains
the account of how this pipeline earned trust before it ran at full scale.
