# Sediment: identity

A short record of how Sediment looks and sounds, so the plugin screen, the
wordpress.org listing and anything added later stay of a piece.

## The idea

Plugins leave layers behind in a database the way water leaves silt: a little
at a time, unnoticed, for years. Sediment drills a core sample and shows you
the layers. That one picture explains the product and drives every visual
choice below. It is used lightly: the copy never makes a geology joke.

## The mark

A drilled core, cut cleanly into four layers that get darker toward the
bottom, with a single grain still settling beside it. The cuts are straight
and slightly tilted, like a sample sawn on a bench; the gaps between layers
are the background showing through, not lines drawn on top. The grain is the
plugin you are about to delete.

- Source: [`../assets/icon.svg`](../assets/icon.svg), on a 64 × 64 grid, on
  the dark Night ground. The plugin screen draws the same core inline (in
  `Sediment_Admin::mark()`) on a flat, rounded square.
- The admin menu icon is a single-colour cut of the mark with three layers,
  drawn for a 20 × 20 grid: [`../sediment/assets/menu-icon.svg`](../sediment/assets/menu-icon.svg).
  Its paths carry `fill="black"` so WordPress can recolour it for every admin
  colour scheme, and it ships base64-encoded in `Sediment_Admin::MENU_ICON`; a
  test keeps the two the same.
- Use the full mark at 24 px or larger. Below that, use the menu icon.
- Don't outline it, recolour the layers, or set it on a busy background.

## Colour

| Name | Hex | Use |
|---|---|---|
| Night | `#1D1915` | The header, the icon's ground |
| Shale | `#23201C` | Text |
| Umber | `#5C4330` | Links in the screen's own UI |
| Clay | `#B0703F` | A layer of the mark, the Options layer, the active tab |
| Sand | `#D4AE74` | A layer of the mark, the grain, highlights |
| Silt | `#EDE4D3` | The top layer, empty bars and tracks |
| Paper | `#FBF8F2` | Quiet surfaces |
| Rust | `#A3391F` | What stays behind |
| Moss | `#3F6B4C` | What gets cleaned up |
| Ochre text | `#8A5A00` | Caveats: versions that differ, conditional cleanup |

On the Night header the same colours are lifted so they hold their contrast:
Rust becomes `#EF9372`, Moss `#97C7A0` and Sand `#EBCB92`. Only the "left
behind" figure takes a colour there; the other figures stay plain, so the one
number that matters reads first.

Surfaces are flat: no textures, glows, gloss or gradient fills. A quick scan,
which is a sketch rather than a survey, is drawn as one: an outlined stone with
`≈` instead of a grade, a dashed bar with faded layers, and a dashed chip.

Rust and Moss are the only two colours that carry meaning on their own, and
they never do so alone: every "Stays" and "Removed" also says so in words.
Each artifact layer in the bars has its own earth tone (defined in
`sediment/assets/admin.css`), always paired with the legend.

The WordPress admin's own blue stays on buttons and focus rings everywhere
except the dark header, where the one button takes Sand so it reads on Night.
Sediment lives inside someone else's interface and should not repaint it.

## Type

- In the admin: the system font stack WordPress already uses, with tabular
  figures for every count so columns of numbers line up.
- Headings Sediment owns (the wordmark in the header, the welcome line and
  the Database panels) are set in Georgia, tight (−0.01 to −0.02em). The
  serif is the only place Sediment shows a voice of its own in type.

## Voice

Plain, specific and a little dry. Write it the way a careful engineer
explains a finding to a site owner.

- Say what happens to the user's site: "Leaves 12 things behind", not
  "12 artifacts detected".
- Give real numbers, and say when a number is a floor or describes a
  different version.
- Never present an unknown as good news. "Not in the Index" is said as
  "this says nothing either way", and an event nothing listens for is "a list
  to check, not a list to delete".
- No exclamation marks, no emoji, no superlatives, no "seamless", "powerful"
  or "unlock".

## Files

- [`banner.html`](banner.html): source for `banner-772x250.png` and
  `banner-1544x500.png`. The commands that render them are at the top of the
  file. The card on the right is a piece of the plugin's own screen, with
  made-up plugin names.
- [`icon.html`](icon.html): renders the PNG icons from `icon.svg`.
- `../assets/`: what goes in the wordpress.org SVN `assets` directory
  (icons, banners, screenshots). It is not part of the plugin zip.
