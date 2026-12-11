# Features

How phPad's features work, for developers. What users can type is in [Writing](writing.md); how to run them in [Operation](operations.md).

![phPad in dark mode, three people in one pad](images/editor-dark.png)

## Pads

- The pad ID is a long random string, and the URL is `/p/<id>`. Because IDs cannot be guessed, the link is the only way to find a pad.
- The first H1 in the pad is its title. It also travels in the URL path (`/p/<id>/Team-meeting`, presentations `/p/<id>/present/<id>/Team-meeting`), updated live with `replaceState`, so a copied link says what it points to; the start page's and the admin list's links carry it too. The server and the router ignore that part (the router compares paths without it, so a new title does not rebuild the view), and the hash stays free for jumps to a section (`#h-…`, footnotes); any other hash (links that carried the title there) is dropped. `frontend/src/titlehash.js`. The browser derives the title live from the text; the server stores it from each checkpoint (for the admin list).
- There is no public list of pads. The browser keeps a "recently opened" list (id, title, last opened) in `localStorage`. This list is per browser and is not synced across devices. The start page asks the server which of them still exist (`GET /api/pads?ids=…`, one request) and marks the others "no longer exists", with a button "Remove N missing pads"; offline, the list stays unmarked.
- Admins can list all pads, search them and delete them. The search (`PadStore::search()`) looks at titles and each pad's newest saved version (checkpoint text): edits from the last minute or two, not saved as a version yet, are not found until then. SQL `LIKE` with `%` and `_` escaped (case-insensitive for ASCII letters only), then a snippet of about 60 characters on each side of the first match, found case-insensitively for all letters. Deleting a pad also deletes its history and its uploaded images, and it tells connected clients that the pad is gone. A pad that does not exist (deleted earlier, or a wrong link) shows "This pad does not exist": its live connection fails with 404, which `EventSource` does not report, so the page asks the API at most every 10 s (`?after=` the highest possible number: an empty answer if the pad exists).

## History

- A browser saves a checkpoint (plain text plus Yjs state) a minute after its last edit, and at the latest 5 minutes after its first unsaved edit while typing goes on (`CHECKPOINT_IDLE`, `CHECKPOINT_MAX` in `sync.js`).
- Raw updates older than the newest checkpoint are deleted (compaction).
- Thinning of old checkpoints (configurable, `history.*`): keep all from the last 7 days, one per day for the last month, one per week for the last year, one per month after that.
- The history drawer shows a version either rendered ("Version") or as the changes since then ("Changes since": a line diff to the current text, `−` removed and `+` added lines, 3 lines of context, longer unchanged stretches collapsed). The diff is the same longest-common-subsequence line diff the Format button uses (`diffLines()` in `frontend/src/format.js`).
- Restore: the browser applies "current text to old text" as a normal edit, so everyone connected sees it live. The restore also creates a new checkpoint, so it can be undone.

## Image uploads

- Config: `uploads.mode` `off` | `on` | `expire`, plus `uploads.ttl_days` for `expire`.
- Allowed types are PNG, JPEG, GIF and WebP. SVG is not allowed. Animated GIFs are rejected with a clear message (re-encoding with GD would keep only the first frame).
- Every image is re-encoded with GD. This strips EXIF data (including location) and blocks polyglot files. A JPEG's EXIF orientation is applied to the pixels first: cameras and phones store photos as the sensor saw them plus a tag saying how to turn them, and without the tag they would show sideways. `Uploads::jpegOrientation()` reads the tag itself (PHP's `exif` extension is optional); the memory check counts a second copy of the image when it has to be turned.
- There is a size limit (`uploads.max_bytes`), a 40-megapixel limit, and before decoding phPad checks that the image fits into PHP's `memory_limit` (about 5 bytes per pixel), answering 413 with the dimensions instead of running out of memory.
- Files are stored outside the webroot with random names. PHP serves them after the same access check as pads.
- Expired files are removed by the cron job or by occasional cleanup during normal requests.
- The preview shows a placeholder for missing images.
- Images from other `https:` sites are allowed in pads (as in HedgeDoc). The Content-Security-Policy otherwise allows only the app's own origin.

## Views

- Three views: editor only, editor + preview, preview only.
- `/help` is a read-only Markdown guide: `frontend/src/help.md`, bundled with the frontend and shown like a pad in split view, without any server state. Prettier skips `help.md` so its syntax examples stay as written; when a Markdown feature is added, add it there too.
- In split view, editor and preview scroll together (like HedgeDoc): rendered blocks carry `data-line` with their source line, and scrolling one side scrolls the other to the same source position, interpolated between the nearest blocks. The side the user works with (mouse over it, scrolling, typing) leads; the other only follows, so they never fight. `frontend/src/scrollsync.js`.
- Admin functions (list, search and delete pads, the [site style](#site-style)) are extra controls in the normal UI, shown only to admins. The list of all pads (without deleting) can be opened to everyone logged in or to everyone (`pad_list`); on the start page it is a page of its own, `/pads`, in a pad a dialog. The "Admin" menu works with the keyboard (arrow keys, Home/End, Escape). The pad list has a refresh button.
- **Download** (toolbar menu): the Markdown as `<title>.md`; a standalone web page (`.html`) with its own small light stylesheet, uploaded images as `data:` URLs (fetched from `/img/…` with the session; images linked from other sites stay links, since the page may not fetch them), diagrams as inline SVG and formulas as MathML (browsers draw it without KaTeX's CSS), no scripts and no links to the server's assets; and "Print or save as PDF", which renders the pad into `.print-root` and prints only that (`@media print` in `style.css`; dark mode applies to the screen only, so print is always light). `frontend/src/export.js`.
- **Format** (toolbar button, Shift+Alt+F in the editor; only for people who may edit) tidies the Markdown with Prettier: tables aligned, `-` for bullets, `_emphasis_`, blank lines around headings. Lines are not rewrapped and code blocks are left alone; phPad's extra syntax (`[TOC]`, `:::info`, `==mark==`, `H~2~O`, ` ```js=5 `, …) passes through unchanged. Prettier (about 370 KB) loads on the first use only. The result is applied as a line diff, each changed block trimmed to the characters that differ, so other people's cursors and their typing elsewhere stay put; if the text changes while Prettier runs, it formats again. It is its own undo step (Ctrl+Z), also right after typing (`frontend/src/format.js`, `applyEdits()` in `editor.js`).
- A read-only editor (people who may only read, and the Markdown guide) can take the focus (`tabindex`, `aria-readonly`), so selecting and copying work, and an attempt to change the text (typing, Enter, Backspace, Delete, cut, paste, undo, drop) shows why it does not work, at most every 4 s (`readOnlyReason` in `editor.js`).
- Ctrl+A anywhere in the editor (also after a click on the line numbers or below the text, where the focus is on CodeMirror's scroll container, not its text) selects the editor's text, not the whole page (`frontend/src/editor.js`).
- While someone else edits the pad, a braille spinner (`⠋⠙⠹…`) runs in front of the tab title, until 3 s after their last edit, so a tab in the background shows activity. In front, because the tab bar cuts off the end of a long title; background tabs run timers at most once a second, so there it turns slower. Cursor moves and your own typing do not count (`frontend/src/views/pad.js`, event `remote-edit` from `sync.js`).
- Your own avatar in the toolbar is a button for changing your display name.
- Closing a tab with edits that have not reached the server yet asks for confirmation (`beforeunload`).
- On `pagehide` a tab removes its cursor at once, with a `fetch(..., {keepalive: true})`, which unlike `sendBeacon` can carry the CSRF header. Otherwise other people would see it for up to 30 s.

## Markdown rendering

- markdown-it with plugins; the editor highlights the GitHub flavour. All output goes through DOMPurify (`frontend/src/markdown.js`).
- Headings get anchors `id="h-<slug>"` (the prefix avoids clashes with page names); a paragraph that is only `[TOC]` (HedgeDoc syntax) becomes a nested, linked table of contents. `frontend/src/toc.js`.
- Checkboxes from `[ ]` / `[x]` anywhere (lists, table cells, mid-sentence; not in code or links), which people who may edit can click: `frontend/src/checkboxes.js` tags each box with its block's source lines and its position there, and a click flips exactly that character as a normal edit.
- Also: tables, strikethrough, footnotes, `==mark==`, `H~2~O`, `x^2^`, definition lists, abbreviations, `:emoji:`, and `:::info` / `:::success` / `:::warning` / `:::danger` boxes with an optional title, and `:::spoiler Title` (a `<details>` block; open ones stay open when the preview is rebuilt).
- Math: `$…$`, `$$…$$` and ` ```math ` (HedgeDoc's and GitHub's syntax). `frontend/src/math.js` has markdown-it rules that only mark the TeX; `renderMath()` draws it with KaTeX, which loads on first use (its stylesheet is in the app's CSS, its fonts load only when a formula needs them). `$…$` follows Pandoc's rules, so "$5 and $10" stays text. KaTeX runs with `trust: false` (no `\href` to `javascript:`), errors show the source in red (`throwOnError: false`), and its output goes through DOMPurify; formulas are cached by source.
- Diagrams: ` ```mermaid ` and ` ```graphviz ` / ` ```dot ` blocks (HedgeDoc's names) become a placeholder with the source, which `frontend/src/diagrams.js` replaces with the drawing. Mermaid (split by esbuild into a chunk per diagram type) and Graphviz (`@viz-js/viz`, 1.5 MB of WebAssembly) load only when a pad has such a block. The SVG goes through DOMPurify's SVG profile, so Mermaid draws its labels as SVG text (`htmlLabels: false`; HTML in `<foreignObject>` would be removed); Mermaid runs with `securityLevel: 'strict'`. Drawings are cached by kind, color scheme and source, since the preview is rebuilt on every keystroke; a drawing in progress is shared, Mermaid draws one at a time. Errors show as a red box with the library's message. Mermaid uses its `base` theme with phPad's colors (accent for shapes, page text and lines), and for pie, bar and line charts eight series colors in a fixed order, validated for colorblind separation and contrast against each mode's background (`SERIES` in `diagrams.js`); with Mermaid's own pastels a single line is almost invisible. Graphviz gets phPad's colors for the current mode as default attributes (`graphAttributes`/`nodeAttributes`/`edgeAttributes`, like its `-G`/`-N`/`-E` options): transparent background, page text, accent-tinted filled nodes; attributes set in the diagram win. Without them it draws black on white, also in dark mode. The CSP allows `'wasm-unsafe-eval'` for Graphviz's WebAssembly (it allows compiling WebAssembly, not `eval` of JavaScript).
- Code blocks have line numbers (a separate column, so highlighting across lines stays intact) and, except in presentations, a copy button. ` ```lang=N ` starts the numbering at N (HedgeDoc syntax; ` ```lang= ` starts at 1), and ` ```lang=0 ` switches the numbers off.
- Syntax highlighting: in the preview and slides with highlight.js (its ~35 common languages), in the editor with CodeMirror's language parsers, each loaded only when a code block uses that language. Both use the same token colors (7 CSS variables). There are 7 color schemes (Dracula, GitHub, One, Solarized, Nord, Monokai, Gruvbox), each with a light and a dark variant. `code_theme` in the config sets the default; each person can choose their own under "Code colors" in the status bar, stored in `localStorage`. The names must match in `Config::CODE_THEMES`, `frontend/src/theme.js` and `style.css`.

## Look

- Modern but simple, not fancy: clean typography, plenty of whitespace, few colors, no heavy animations or UI framework.
- Fonts: Fira Sans for the UI and rendered text, Fira Code (with its ligatures) for the editor and code. Both are self-hosted from the build (Fontsource packages), so no requests go to font services.
- Accent color from the PHP logo palette (`#474A8A`, `#787CB5`, `#B0B3D6`), used sparingly: primary buttons, links, focus ring, the active view button, text selection, info boxes, the "ph" in the logo, the favicon and a 3 px line at the top of the header. Light mode uses `#474A8A` (white text on buttons), dark mode `#B0B3D6` (dark text on buttons); `#787CB5` is the top line and selection.
- Dark mode follows the system setting (`prefers-color-scheme`) unless the person chose Light or Dark under "Theme" in the status bar (stored per browser in `localStorage`, applied as `<html data-theme>` before anything renders). All colors are CSS variables with a light and a dark set; each dark block in `style.css` exists twice, once under the media query (`:root:not([data-theme='light'])`) and once for the choice (`:root[data-theme='dark']`), both only for screens, so printing stays light. Diagrams are drawn in the mode's colors and drawn again on the `themechange` event (`frontend/src/theme.js`). The presentation stage is always dark; the slide itself follows the theme.

## Tags

With `tags` in the config (`admins` or `editors`, default `off`), pads get tags, for example `meeting` or `project x`.

- **Who:** only people who may both see the list of all pads (`pad_list`) and edit pads (`access`) see tags, anywhere: in the pad, on the start page, in the list and in the API. With `editors` they all set tags and create new ones; with `admins` only admins do, the others see them.
- **In a pad:** a bar under the toolbar shows its tags, each a link to the list of pads with that tag. Typing in "Add tag" suggests the tags in use, with their number of pads (a `<datalist>`), and names a tag that does not exist yet ("Enter creates the new tag …"), so a typo does not quietly start a second tag. Enter or a comma adds it, × removes it, Backspace in the empty field removes the last one. Others with the pad open see the change at once.
- **Normalized:** spaces trimmed and collapsed, lowercase, at most 40 characters, no commas; at most 20 per pad.
- **Start page:** the tags in use with their number of pads. A click opens `/pads?tag=…`, the list of all pads with that tag; more tags narrow it (pads with all of them), and the address can be bookmarked or shared. From there, "New pad tagged …" creates a pad that already has the tags.
- **Renaming and merging** (admins): "Rename or merge tag…" on the list of one tag renames it on every pad; renaming to an existing tag merges the two.
- **Switched off** again, the tags stay in the database and come back when tags are switched on. Tags are not part of a pad's history.

## Site style

Admins can give the site its own look and name: "Site style" on the start page or in a pad's Admin menu opens `/admin/style`, which looks like a pad with a CSS editor (`frontend/src/views/style.js`).

- **What can be changed:** the CSS variables of `style.css` (colors, fonts, shadows), each light and dark. The editor starts with `app/templates/custom.css`, every variable commented out and explained. The variables are the stable interface: a test keeps the template's names in `style.css`, and renaming one needs a changelog entry. Class names may change with any version. Fonts must be on the viewer's system or phPad's own (the CSP allows no web fonts from elsewhere); `url()` images and `data:` URLs work.
- **Title:** front matter at the start (`---` / `title: Team notes` / `---`) replaces "phPad" in every tab title. Only `title` is accepted; other keys are refused, so new ones can be added later.
- **Trying it out:** what is typed applies to the editor's own page at once ("Try it here" switches it off). The page itself never uses the published style, so a broken one cannot hide it; `?nocustom` on any address shows the site without the style, and on the editor starts with trying out off.
- **Publish** formats the CSS with Prettier first (the same as the Format button, Shift+Alt+F) and refuses what Prettier cannot read, with its message. If another admin published since the editor was opened, it asks before replacing theirs. An unpublished draft stays in the browser (`localStorage`) and comes back after a reload.
- **Other pages switch without reloading:** every response carries `X-Phpad-Style` (the style's hash). When it changes, `frontend/src/sitestyle.js` loads the new stylesheet next to the old one and removes the old one once the new one has loaded, and updates the tab title. A page where someone types notices it with the next keystrokes, an idle one within a minute (the version check).
- **History:** the last 128 published versions, in the same drawer as a pad's history: preview, changes since, and "Load into the editor" (published again only by Publish).
- With several tenants each site has its own style.

## Presentations

- Slides are separated by `---` (or `----`). A slide is the largest 16:9 area that fits the window (thin margin), and its text scales with it, so a slide looks the same on a laptop and a projector. The controls float over the slide and fade out after 2.5 s without mouse movement (they stay while hovered or focused); `F` or the button toggles fullscreen. Arrow keys, Page Up/Down, Space, Home and End navigate.
- `----` is HedgeDoc's vertical slide; phPad shows those in one row with the others. A line starting with `Note:` (reveal.js, HedgeDoc) starts the slide's speaker notes, which only the speaker view shows (`slideNotes()` in `markdown.js`).
- "Speaker view" (presenter only) opens `…/present/<pid>?speaker` in a second window, for the presenter's own screen: the slide, the next slide, the notes and a clock. `window.open` copies the tab's `sessionStorage`, so the window has the control token too; both windows control the presentation. Slide messages carry the sending tab's client id: the presenter's other window follows them, the sender ignores its own echo (otherwise quick clicks could jump back).
- Starting a presentation creates a presentation ID. The link contains the pad ID and the presentation ID. Everyone who opens that link follows the presenter's current slide.
- The presenter gets a control token, stored in their browser. Viewers only follow.
- Slide changes are published over nchan. The current slide is also stored in SQLite, so late joiners start on the right slide.
- Viewers have a "follow presenter" checkbox, checked by default. When a viewer changes slides on their own, it unchecks itself. Checking it again jumps back to the presenter's slide.
- A presentation ends when the presenter clicks "end", or when the presenter's browser is gone: the presenter's page sends a heartbeat every ~10 s, and after ~30 s without one the presentation ends. This grace period means a quick reload does not end it. There is deliberately no `sendBeacon` on `pagehide`: that event also fires on a reload.
- When a presentation ends, viewers see an "ended" notice with a link to the pad.
