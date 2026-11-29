# Markdown guide

This page shows everything phPad can render. The left side is the source, the right side the result; they scroll together. Nothing here can be changed. Open a new pad to try things out.

[TOC]

A line with only `[TOC]` becomes the table of contents above: a link to every heading in the pad.

## Text

Plain paragraphs need nothing special. Line breaks inside a paragraph are joined; an empty line starts a new paragraph.

*Italic* with `*stars*` or `_underscores_`, **bold** with `**double stars**`, ***both*** with three, ~~strikethrough~~ with `~~tildes~~`, ==highlighted== with `==equals==`.

Sub- and superscript: H~2~O with `H~2~O`, E = mc^2^ with `mc^2^`.

`Inline code` uses single backticks. Typography is tidied up automatically: "quotes", -- dashes --- and ... ellipses, (c) and (tm).

Emoji by name: :smile: :tada: :rocket: :+1: — written as `:smile:` and so on.

## Headings

Headings use one to six `#`. The first level-1 heading (`# …`) becomes the pad's title.

### Third level

#### Fourth level

## Links and images

A [link](https://php.net) is `[text](url)`, and bare URLs like https://php.net become links by themselves.

Images are `![description](url)`. Paste or upload an image into a pad and phPad inserts this for you:

![A small purple square](data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' width='120' height='60'%3E%3Crect width='120' height='60' rx='8' fill='%23474A8A'/%3E%3C/svg%3E)

## Lists

- Bullets start with `-`, `*` or `+`
- Indent for a nested list
    - like this
    - and this

1. Numbered lists start with `1.`
2. The numbers count up by themselves
3. Even if every item says `1.`

## Checkboxes

`[ ]` and `[x]` become checkboxes anywhere. In a pad, people who may edit can click them, and the text changes for everyone. Here they are read-only.

- [x] At the start of a list item
- [ ] Still to do

| Task   | Done |
| ------ | :--: |
| Tables | [x]  |
| Math   | [ ]  |

Or in the middle of a sentence: [ ] not yet, [x] done.

## Tables

| Column | Aligned left | Centred | Right |
| ------ | :----------- | :-----: | ----: |
| Tea    | green        |    2    |  1.50 |
| Coffee | black        |    1    |  2.00 |

The second line sets the alignment: `:---` left, `:---:` centred, `---:` right.

## Code

Fenced with three backticks and a language name. Lines are numbered:

```php
<?php
// load a pad by its id
function load(string $id): array {
    return ['id' => $id, 'title' => 'Markdown guide'];
}
```

`=N` after the language starts the numbering at N, here ` ```bash=100 `:

```bash=100
# the next line is line 101
make deploy
```

`=0` switches the line numbers off, here ` ```bash=0 `:

```bash=0
make deploy
```

Without a language there is no highlighting, but still line numbers:

```
plain text block
```

Hover over a code block to copy it. The color scheme is selectable at the bottom right ("Code colors").

## Math

Formulas in TeX, drawn with [KaTeX](https://katex.org/): inline between single dollars, like $e^{i\pi} + 1 = 0$, or on their own between double dollars:

$$
\sum_{i=1}^{n} i = \frac{n(n+1)}{2}
$$

A code block marked `math` works too. Prices like $5 and $10 stay text: after the opening dollar comes no space, before the closing one neither. `\$` is always a dollar sign.

## Diagrams

A code block marked `mermaid` draws a [Mermaid](https://mermaid.js.org/) diagram:

```mermaid
graph LR
  Write --> Review
  Review -->|ok| Ship
  Review -->|no| Write
```

Mermaid also draws charts: `pie`, and `xychart` with `bar` and `line` rows:

```mermaid
pie title Pets
  "Dogs" : 386
  "Cats" : 85
  "Fish" : 40
```

```mermaid
xychart
  title "Sales"
  x-axis [jan, feb, mar, apr]
  y-axis "Revenue" 0 --> 100
  bar [30, 60, 45, 80]
  line [20, 50, 70, 65]
```

`graphviz` (or `dot`) draws one in [Graphviz](https://graphviz.org/)'s DOT language:

```graphviz
digraph { rankdir=LR; idea -> draft -> done }
```

## Quotes and dividers

> A quote starts with `>`.
>
> > Quotes can be nested.

A line with only `---` draws a divider, and in presentations it starts a new slide.

## Boxes

:::info Good to know
`:::info` with an optional title, closed with `:::`.
:::

:::success
`:::success` for good news.
:::

:::warning Careful
`:::warning` for things to watch out for.
:::

:::danger
`:::danger` for things that break.
:::

:::spoiler Click to open
`:::spoiler` with an optional title hides its content until it is clicked.
:::

## Footnotes

A footnote marker looks like this[^1], and the note itself can be anywhere in the pad[^note].

[^1]: Written as `[^1]` in the text and `[^1]: …` for the note.

[^note]: Notes can have names instead of numbers, like `[^note]`.

## Definition lists

Pad
: A document that several people can edit at the same time.

Checkpoint
: A saved version of a pad, shown in the history.

## Abbreviations

*[HTML]: Hyper Text Markup Language
*[PHP]: PHP: Hypertext Preprocessor

Abbreviations explain themselves on hover: HTML and PHP. They are defined anywhere with `*[HTML]: Hyper Text Markup Language`.

## HTML

Some HTML works, like <kbd>Ctrl</kbd> + <kbd>C</kbd> or <details><summary>a collapsible section</summary>with hidden content</details>

Scripts and other dangerous HTML are removed.

## Tidying up

The format button in the toolbar (or <kbd>Shift</kbd> + <kbd>Alt</kbd> + <kbd>F</kbd>) tidies the Markdown: tables aligned, bullets and emphasis made uniform, blank lines around headings. <kbd>Ctrl</kbd> + <kbd>Z</kbd> undoes it.

## Presentations

"Present" in a pad's toolbar shows the pad as slides, split at lines with only `---` (or `----`). Everyone with the viewer link follows along.

A line starting with `Note:` begins the slide's speaker notes: they are not on the slide. "Speaker view" opens a second window for your own screen with the notes, the next slide and a clock; both windows control the presentation.
