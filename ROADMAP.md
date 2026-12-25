# Roadmap

Where Sediment is going, and what each release has to prove before the next one
starts. Every release ships publicly on its own, so a pause between any two
still leaves something finished.

Current: **v0.17.0**. The Index has shipped, 0.10 through 0.13 hardened what it
stands on, and since 0.17 the analyzer itself runs inside WordPress. What
remains before 1.0 is thirty days of the schema holding.

## What is already proven

- Detection across options, tables, cron, transients, all four metadata types,
  roles, capabilities, post types, taxonomies, directories, rewrite rules, and
  Action Scheduler.
- A generated `uninstall.php` executed against a real WordPress and MySQL in CI,
  removing exactly the plugin's own data — including the timeout row a transient
  quietly writes — and leaving every core option and table standing.
- Memory bounded to the largest single file rather than the whole tree, so a
  scan of a 1,670-file plugin peaks around 36 MB.

## What is not

- Only two real plugins have been hand-verified against a target of ten.
- The original ">80% resolution" target does not survive contact with large
  plugins (~62% measured on Yoast SEO), and the metric itself is questionable —
  see 0.6.

---

## 0.6 — Proof

Stop arguing from two data points.

- `sediment fetch` — download a pinned plugin version from wordpress.org.
- A ten-plugin golden corpus spanning the grade range and the awkward shapes,
  fetched by pinned version in CI, with expected manifests committed and any
  drift failing the build.
- **Artifact recall measured against runtime ground truth**: activate a real
  plugin, snapshot everything it writes, compare against the manifest. A
  call-site percentage can be moved by a single settings wrapper; what actually
  matters is how much of a plugin's real footprint was found.
- An evidence-based resolution target replacing the original guess.
- Published on Packagist, making `composer require` true.

**Done when:** ten of ten golden manifests are green, and both the call-site
distribution and runtime recall are measured and published.

## 0.7 — shipped

Wrapper resolution landed but moved pooled resolution only 77% -> 78%; see
`docs/corpus.md` for why and what the remainder actually is. The ">80% pooled"
target is still open and now needs a different approach than one more static hop.

## 0.7 (original plan) — Reach

Close the measured gaps; make batch survive the real world.

- Bounded one-hop wrapper resolution — a plugin function whose parameter flows
  into a detection sink, resolved per literal call site. Anything needing more
  than one hop stays `dynamic`; under-claiming is the product.
- Grades annotated with their coverage, so a letter is never awarded on evidence
  that was mostly missing.
- Batch hardening: a child process per plugin, wall-clock timeout, memory cap,
  resumable state, and a machine-readable error log.
- A pilot index over the top 500 plugins — unannounced, whose job is to break
  the schema while breaking is still cheap.

**Done when:** a 500-plugin run completes unattended with no hangs, and the
schema changes the pilot demands are written up.

## 0.8 — shipped

The manifest became an API: `schema/manifest.schema.json` (frozen at
`schema_version: "2.0"`, with `1.0` self-identifying as alpha output), every
manifest the suite produces validated against it in CI, and `docs/stability.md`
stating what is covered, what is not, and how deprecation works.

It also finished what 0.7 left open: `batch` now scans each plugin in its own
child process under a wall-clock timeout and a memory cap, so one pathological
plugin costs one report line instead of the run.

**The 500-plugin pilot ran with 0.8.1** — 500 of 500 top-popularity plugins
scanned unattended in 83 minutes with zero failures, hangs, or timeouts, and
all 500 manifests valid against the frozen schema. It demanded no schema
change, two `fetch` fixes (shipped in 0.8.1), and one pipeline rule for the
Index (scan from slug-named directories). `docs/pilot.md` records the run and
the first ecosystem-scale numbers: only 18 of 500 plugins remove everything
they create. The gate before 0.9 is met.

## 0.8 (original plan) — Contract

The manifest becomes an API. Deliberately boring.

- A JSON Schema file, with every manifest CI produces validated against it.
- Every breaking schema change lands here, at once, and the schema freezes at
  `schema_version: "2.0"` — so the manifests already published under a mutable
  `"1.0"` remain self-identifying as alpha output.
- A stability document: what semantic versioning covers (the manifest, exit
  codes, flags) and what it does not (terminal output, any given plugin's grade).
- A deprecation policy.

**Done when:** someone could build a consumer from the schema and the docs alone.

## 0.9 — shipped

The Index is published on the
[`index-data`](https://github.com/SNO7E-G/Sediment/tree/index-data) branch,
CC0: 4,995 manifests, the reverse lookup, aggregate stats, provenance with
per-archive checksums, and the QA report — with **"zero WordPress core
artifacts" asserted across every published manifest**, enforced by the
`sediment index` build gate rather than trusted. Ten CI runners produce the
whole dataset from the pinned list in under fourteen minutes, so it is
reproducible by anyone, not an artifact of one machine. The write-up is
`docs/index.md`; the headline is that only 210 of 4,995 plugins remove
everything they create.

Two departures from the plan as written, recorded rather than hidden: the
run is re-fetched per shard on CI instead of "cached and resumable" on one
machine — reproducibility replaced resumability once the run cost fourteen
minutes — and the QA report covers anomalies and build-time assertions, with
runtime sampling standing on the live-WordPress CI suite that has proven the
generated uninstall.php against a real database since 0.5.

## 0.9 (original plan) — Public

The Index ships. This is the release candidate.

- A full run over the top 5,000 plugins, cached and resumable.
- The published Index: per-plugin manifests, a reverse lookup from artifact key
  to owning plugin, aggregate stats, and a QA report covering anomalies and
  sampled runtime checks. CC0, covering wordpress.org's public GPL corpus only.
- The write-up of what 5,000 plugins actually leave behind.

**Done when:** the Index is published, and "zero WordPress core artifacts" is
asserted across all 5,000 manifests rather than only across fixtures.

## 0.10 to 0.13 — shipped

None of these releases was on the original plan. All four came from auditing
the analyzer against the corpus it grades.

0.10 added drop-in and `mu-plugins` detection, which made the manifest schema
2.1 (an additive change), and hardened the pipeline: PHPStan at max level, error
codes, a Windows CI job, and an attested PHAR.

0.11 closed the ways a scan could claim more than the source proves, and credited
cleanup that real plugins perform:

- **Safety.** A wrapper that rewrites its parameter no longer names its callers'
  keys. Generated `uninstall.php` comments cannot become code. A shared drop-in
  slot is deleted only while it still names the plugin.
- **Accuracy.** Cleanup in deactivation hooks, through call chains, in bulk
  `DELETE … LIKE`, and in literal loops is now credited. More cleanup gates are
  recognised, and core roles, capabilities, and meta move to `modifies_core`.
- **Robustness.** Long concatenations resolve in linear time, and a file with a
  syntax error keeps its readable part.
- **Pipeline.** A release now publishes only after the full suite passes.

The changes move published grades, so the Index is rebuilt from 0.11.

0.12 finished that audit:

- **Multisite.** Removals are matched by scope, so `delete_site_option()` no
  longer credits `update_option()`, and the generated `uninstall.php` removes
  per-site data from every site on a network.
- **Contract.** `check` and `diff` exit 2 for a usage or I/O error and 1 only
  for a failed gate, and `diff` flags an option that starts autoloading and a
  drop in coverage.
- **Pipeline.** Manifests are written atomically, CI actions are pinned to
  commits, the live WordPress test runs a checksummed release, and the Index
  gate counts coverage against the pinned list.

0.13 is a stabilization release, cut instead of 1.0 so the last changes get
their thirty days:

- **Speed.** Scans are 4 to 10 times faster — one walk of each syntax tree for
  every detector, and files parsed once when memory allows — with every golden
  manifest byte-identical to the slower code's.
- **Resolution.** Namespaced, enum, interface, and trait keys, inherited
  wrappers, `__NAMESPACE__` uninstall hooks, and the uploads directory resolve;
  a wrapper that branches on its key is no longer expanded past the branch.
- **Coverage.** Blog and user options, `maybe_create_table`, `dbDelta` arrays,
  `remove_cap`, `$wpdb->delete()`, and directory removals are read.
- **CI.** `check --format=github|sarif` puts the footprint on the pull request.
- **Index.** The pinned list is refreshed to today's versions, and the dataset
  is rebuilt with 0.13.

## 0.14 — shipped

Also off the original plan, and pulled forward because people asked:

- **Inputs.** Every command takes a `.zip` or a wordpress.org `slug@version`
  as well as a directory.
- **A WordPress plugin, backed by the Index.** Tools → Plugin Leftovers shows
  what each installed plugin leaves behind and what of it is in the database
  now. It reads the published Index rather than running the analyzer, which
  sidesteps every blocker listed for the Inspector below: it runs on PHP 7.4,
  bundles no dependencies, and does no long scans. The cost is coverage: only
  plugins in the Index can be shown.
- **Index.** Manifests are filed in two-letter folders so GitHub lists them
  all, and the pinned list grows to 6,000 plugins.

## 0.15 — shipped

- **The plugin, ready for wordpress.org.** Its own Sediment menu item, a
  Database view (autoload weight by plugin, the largest autoloaded options,
  scheduled events nothing listens for), presence checks for transients, cron
  and metadata, and a Site Health check. All of it reads the site itself; only
  the lookup contacts the Index.
- **Next for the plugin:** naming leftovers from plugins that are already
  gone. That needs the Index to publish who-owns-what for options and cron
  hooks in a form small enough to fetch, which is an Index pipeline change.

## 0.16 — shipped

- **A quick scan** for what the Index does not cover, and a Coverage view that
  shows where each answer comes from.
- **On wordpress.org.** Each release publishes there by itself.

## 0.17 — shipped

- **The analyzer inside the WordPress plugin.** This was the Inspector, planned
  for after 1.0. Its blockers turned out to be smaller than they looked: the
  schema has been frozen since 0.8, the analyzer needed one change to run on PHP
  8.1, one dependency needed its own namespace, and a scan that can be stored
  between files needs no job queue.
- The proof is the golden corpus: the packaged analyzer, on PHP 8.1 at 256 MB
  and pausing every half second, must produce the same ten manifests.

## 0.18 — shipped

- **Names the code does not spell out.** When a plugin builds an option name at
  runtime, the site's own database often holds the finished name. Matching the
  two gives a likely owner, always labelled as likely, and never used for a
  grade.
- Widgets, options written with raw SQL, and the options behind registered and
  Customizer settings.

## 0.19 — next

- **Less work per scan**: each file read once instead of twice, and only changed
  files read again. It ships only if the time and memory saved are real.

## 1.0 — Stable

Nothing new. That is the feature.

Thirty days after 0.9 with no schema-breaking defect reported. Anything that
surfaces is a 0.9.x patch and resets the clock. Then the alpha notice comes off
and semantic versioning applies.

1.0 means *proven and safe to depend on* — not feature-complete, which the
analyzer has been since 0.3.0.

---

## After 1.0

Safe deletion, with snapshots and undo, comes only once attribution has a clean record with real users.

## Deliberately not on this roadmap

A public leaderboard ranking named plugins, a corrections-submission pipeline
before anyone has submitted a correction, a configuration file no feature needs,
and a hosted service. Each is recorded in the project spec with the reasoning.
