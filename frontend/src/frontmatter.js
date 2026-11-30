// The front matter of the site style (views/style.js), read the way the server reads it (Styles::parse()):
//   ---
//   title: Team notes
//   ---
//   :root { … }

const FRONT_MATTER = /^---\r?\n(?:[\s\S]*?\r?\n)?---[ \t]*(?:\r?\n|$)/;

/** The CSS part of a style's source. */
export function cssOf(source) {
    return source.replace(FRONT_MATTER, '');
}

/** The title from the front matter, '' without one (comment lines start with #). */
export function titleOf(source) {
    const m = source.match(FRONT_MATTER)?.[0].match(/^[ \t]*title[ \t]*:[ \t]*(.*?)[ \t]*\r?$/m);
    return m ? m[1].replace(/^(["'])(.*)\1$/, '$2') : '';
}
