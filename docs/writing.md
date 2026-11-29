# Writing

Pads are Markdown (CommonMark) with a live preview. The built-in **Markdown guide** (`/help`, linked from the start page and from every pad's toolbar) shows every feature with its source, read-only.

The first `# heading` is the pad's title: it appears in the toolbar, the start page's list and the link.

Besides normal Markdown, pads support:

| Feature                  | Syntax                                                                                                                                                                                                                                       |
| ------------------------ | -------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| Tables                   | `\| Name \| Qty \|`, then `\|---\|---:\|`, then rows                                                                                                                                                                                         |
| Table of contents        | a line with only `[TOC]` lists and links all headings; headings can also be linked directly as `#h-heading-name`                                                                                                                             |
| Checkboxes               | `[ ]` and `[x]` anywhere: in lists (`- [ ] open`), table cells or mid-sentence. People who may edit can click them, which changes the text for everyone.                                                                                     |
| Code with highlighting   | three backticks plus a language, e.g. ` ```php `. Lines are numbered; ` ```bash=100 ` starts at 100. ` ```bash=0 ` switches the numbers off. A button copies the code.                                                                       |
| Footnotes                | `text[^1]`, and somewhere `[^1]: the note`                                                                                                                                                                                                   |
| Highlight, strikethrough | `==marked==`, `~~gone~~`                                                                                                                                                                                                                     |
| Subscript, superscript   | `H~2~O`, `x^2^`                                                                                                                                                                                                                              |
| Emoji                    | `:smile:`, `:tada:`                                                                                                                                                                                                                          |
| Boxes                    | `:::info Title` … `:::` (also `success`, `warning`, `danger`); `:::spoiler Title` … `:::` is collapsed until clicked                                                                                                                         |
| Definition lists         | a term, then a line starting with `: `                                                                                                                                                                                                       |
| Abbreviations            | `*[HTML]: Hyper Text Markup Language`                                                                                                                                                                                                        |
| Images                   | paste an image into the editor or use the image button in the toolbar (when uploads are on), or link one from another `https:` site                                                                                                          |
| Slides                   | a line with only `---` (or `----`) starts a new slide; `Note:` at the start of a line begins the slide's speaker notes                                                                                                                       |
| Math                     | `$e^{i\pi}+1=0$` inline, `$$ … $$` (on one line, or `$$` on lines of their own) or a ` ```math ` block for display; TeX, drawn with KaTeX                                                                                                    |
| Diagrams                 | a code block marked ` ```mermaid ` ([Mermaid](https://mermaid.js.org/): flowcharts, sequence diagrams, pie, bar and line charts (`pie`, `xychart`), Gantt charts, …) or ` ```graphviz ` / ` ```dot ` ([Graphviz](https://graphviz.org/) DOT) |
