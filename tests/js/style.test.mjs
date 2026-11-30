// The site style in the browser: front matter read like the server reads it (Styles::parse()), and the
// template already formatted the way the editor's Format button and Publish format it.
//   node --test tests/js/*.test.mjs   (make test-js)

import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';
import { cssOf, titleOf } from '../../frontend/src/frontmatter.js';
import { formatCss } from '../../frontend/src/format.js';

const template = readFileSync(fileURLToPath(import.meta.resolve('../../app/templates/custom.css')), 'utf8');

test('the front matter gives the title, the rest is the CSS', () => {
    const source = '---\n# a comment\ntitle: Team notes\n---\n:root { --accent: red; }\n';
    assert.equal(titleOf(source), 'Team notes');
    assert.equal(cssOf(source), ':root { --accent: red; }\n');
    assert.equal(titleOf("---\ntitle: 'Quoted'\n---"), 'Quoted');
    assert.equal(titleOf('---\r\ntitle: Windows\r\n---\r\na {}'), 'Windows');
    assert.equal(cssOf('---\r\ntitle: Windows\r\n---\r\na {}'), 'a {}');
    assert.equal(cssOf('---\n---\na {}'), 'a {}', 'empty front matter');
});

test('without front matter everything is CSS', () => {
    assert.equal(titleOf('a {}'), '');
    assert.equal(cssOf('a {}\n---\ntitle: x\n---\n'), 'a {}\n---\ntitle: x\n---\n', 'only at the very start');
    assert.equal(cssOf('---\ntitle: x\n'), '---\ntitle: x\n', 'not closed: the server refuses it');
});

test('the template has no title yet, and Prettier leaves it as it is', async () => {
    assert.equal(titleOf(template), '');
    assert.equal(await formatCss(template), template);
});

test('Prettier keeps the front matter and refuses broken CSS', async () => {
    assert.equal(
        await formatCss('---\ntitle: A\n---\na{color:red}'),
        '---\ntitle: A\n---\n\na {\n    color: red;\n}\n',
    );
    await assert.rejects(formatCss('a { color: red;'), /CssSyntaxError|Unclosed/);
});
