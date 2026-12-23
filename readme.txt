=== DolPress ===
Contributors: noughtdigital
Tags: editor, doldoc, templeos, gutenberg, documents
Requires at least: 6.7
Tested up to: 7.2
Requires PHP: 8.1
Stable tag: 0.2.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

DolDoc-inspired document editor for WordPress by Nought Digital. Inspired by TempleOS DolDoc; not TempleOS and not a HolyC runtime.

== Description ==

DolPress replaces Gutenberg and the Classic Editor for selected public post types with one continuous document. Authors write DolPress source using `$XX,...$` commands, switch between source, rendered, and split modes, and publish through native WordPress save, revision, preview, and REST workflows.

DolPress is inspired by TempleOS DolDoc. It is not an emulator, does not run HolyC, and does not execute PHP, JavaScript, SQL, or shell from document source. Original `.DD` files are not guaranteed to import unchanged.

= Commands =

Presentation: TX, CR, FG, BG, UL, IV, HL, LK, BT, TR, IM, HR.
Layout: SR, TB, PB, PL, LM, RM, HD, FO, ID, FD, BD, WW, BK, SX, SY, CM, AN, MK, CU, PT, CL.
Widgets: DA, CB, LS, MU, HX.
Macros: MA.
Media: SP, SO, IB, IS, HC (HC is kses-filtered and off by default).
Editor-only: ER (error marker, shown in the editor preview only).
WordPress: WS, WG, WT, WA, WN, WL, WP, WC, WX, WM, WB.

Use `H=2` to `H=6` on `$TX$` for headings, so readers using a screen reader can move around the page.

Flags turn on with `+` and off with `-`, as in native DolDoc (for example `$MU-UL,...$`). Commands with no meaning on a web page (PL, CU, and HolyC-only flags) are accepted and ignored; the editor notes this once per document.

Trees use native `$TR$` plus `$ID$` indent scope, or the DolPress `$/TR$` closer. Links accept `URL=` or DolDoc `A=` types (FI, FA, FF, FL, MN, AN); MN, AN and bare names link to `$AN$` or `$MK$` targets in the same document. Address-eval `AD:` is rejected. Macros map to allowlisted actions only.

See the plugin `examples/welcome.dolpress` file for a copyable starter document.

= Existing content =

Turning DolPress on does not change what you already have. Posts that hold blocks, HTML, shortcodes, or several lines of plain text keep their own editor and are shown exactly as before. To convert one, choose "Edit in DolPress" under its title in the post list. New and empty posts of the selected types open in DolPress.

Developers can decide per post with the `dolpress/is_document` filter, which receives the current answer and the `WP_Post`.

= Recovery =

* Settings > DolPress > Emergency disable restores the native editor.
* Administrators can open a post with a capability- and nonce-protected safe-mode link from the editor toolbar.
* Deactivation restores Gutenberg or Classic Editor. Posts are never deleted.

== Installation ==

1. Upload the DolPress ZIP through Plugins > Add New > Upload Plugin.
2. Activate DolPress.
3. Open Settings > DolPress to choose post types, limits, caching, and emergency disable.
4. Add a post or page. DolPress loads instead of Gutenberg for enabled types; posts written in another editor keep it.

== Changelog ==

= 0.2.0 =
* Posts written in another editor keep that editor and their output. "Edit in DolPress" in the post list converts one.
* Headings: `$TX,"Title",H=2$` (levels 2 to 6).
* Security: a visitor's password for one post no longer shows its text to others through a cached page, and content replaced by a membership plugin stays replaced.
* Saving covers the title and never overwrites one someone else changed, new posts become drafts, and new or previewed posts no longer report a false conflict.
* Fields can be saved from the editor preview, and backslashes are kept.
* Excerpts and search and sharing descriptions show readable text instead of commands, and never text that a password or a membership plugin hides.
* Text such as `a<b` is no longer cut off when someone who may not write HTML saves it, such as an author.
* Failed saves are tried again, and sprites are kept after signing in again.
* A comment form in a document is the one WordPress makes, with its spam traps and captcha, and no longer takes over the labels and reply links of the form of the theme.
* On right-to-left sites commands stay in order while editing, and trees, indents and margins follow the direction of the text.
* Readable colours on light and dark backgrounds, no sideways scrolling on phones, and a keyboard-friendly command palette.
* Songs can be stopped, and listed problems link to their place in the source.
* Fewer database queries and cache refreshes; scripts load only where a document needs them.

= 0.1.0 =
* Initial Nought Digital MVP.

== Upgrade Notice ==

= 0.2.0 =
Fixes a private-content leak and data-loss bugs. Recommended for every site.

= 0.1.0 =
First public MVP.

== Security ==

Report vulnerabilities privately to jake@nought.digital. DolPress never executes PHP, JavaScript, SQL, shell, or HolyC from document source.
