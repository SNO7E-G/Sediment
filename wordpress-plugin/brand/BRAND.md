# Sediment: identity

A short record of how Sediment looks and sounds, so the plugin screen, the
wordpress.org listing and anything added later stay of a piece.

## The idea

Plugins leave layers behind in a database the way water leaves silt: a little
at a time, unnoticed, for years. Sediment takes a core sample and shows you
the layers. That one picture explains the product and drives every visual
choice below. It is used lightly: the copy never makes a geology joke.

## The mark

Five strata under a pale sky, with a single grain still settling. The bands
are hand-drawn curves rather than a pattern, and they get darker and heavier
toward the bottom, the way real sediment does. The grain is the plugin you
are about to delete.

- Source: [`../assets/icon.svg`](../assets/icon.svg), on a 64 × 64 grid.
- On the plugin screen it sits at 44 px with an 11 px corner radius and a
  hairline ring, so it holds its edge on the grey admin background.
- Below 20 px the grain disappears into the bands; use the mark at 24 px or
  larger.
- Don't outline it, recolour it, add a gradient or put it on a busy
  background.

## Colour

| Name | Hex | Use |
|---|---|---|
| Shale | `#23201C` | Text, the lowest stratum |
| Umber | `#5C4330` | The grain, links in the screen's own UI |
| Clay | `#B0703F` | Mid stratum, the Options layer |
| Sand | `#D4AE74` | Upper stratum, highlights |
| Silt | `#EDE4D3` | Sky, empty bars |
| Paper | `#FBF8F2` | Panel backgrounds |
| Rust | `#A3391F` | What stays behind |
| Moss | `#3F6B4C` | What gets cleaned up |
| Ochre text | `#8A5A00` | Caveats: versions that differ, conditional cleanup |

Rust and Moss are the only two colours that carry meaning on their own, and
they never do so alone: every "Stays" and "Removed" also says so in words.
Each artifact layer in the bars has its own earth tone (defined in
`sediment/assets/admin.css`), always paired with the legend.

The WordPress admin's own blue stays on buttons and focus rings. Sediment
lives inside someone else's interface and should not repaint it.

## Type

- In the admin: the system font stack WordPress already uses, with tabular
  figures for every count so columns of numbers line up.
- On the banner: Georgia for the wordmark, set tight (−0.02em), and the
  system sans for the line under it. The serif is the only place Sediment
  shows a voice of its own in type.

## Voice

Plain, specific and a little dry. Write it the way a careful engineer
explains a finding to a site owner.

- Say what happens to the user's site: "Leaves 12 things behind", not
  "12 artifacts detected".
- Give real numbers, and say when a number is a floor or describes a
  different version.
- Never present an unknown as good news. "Not in the Index" is said as
  "this says nothing either way".
- No exclamation marks, no emoji, no superlatives, no "seamless", "powerful"
  or "unlock".

## Files

- [`banner.html`](banner.html): source for `banner-772x250.png` and
  `banner-1544x500.png`. The commands that render them are at the top of the
  file.
- [`icon.html`](icon.html): renders the PNG icons from `icon.svg`.
- `../assets/`: what goes in the wordpress.org SVN `assets` directory
  (icons, banners, screenshots). It is not part of the plugin zip.
