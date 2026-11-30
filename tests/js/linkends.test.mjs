// Bare URLs end before a trailing ~ or _, as on GitHub (frontend/src/linkends.js).
//   node --test tests/js/*.test.mjs   (make test-js)

import { test } from 'node:test';
import assert from 'node:assert/strict';
import MarkdownIt from 'markdown-it';
import { linkEnds } from '../../frontend/src/linkends.js';

const md = new MarkdownIt({ linkify: true }).use(linkEnds);
const render = (s) => md.renderInline(s);

test('strikethrough and emphasis around a URL close after it', () => {
    assert.equal(
        render('~~TOTP-Maschine https://trustissue.readthedocs.io~~'),
        '<s>TOTP-Maschine <a href="https://trustissue.readthedocs.io">https://trustissue.readthedocs.io</a></s>',
    );
    assert.equal(
        render('_see https://example.com_'),
        '<em>see <a href="https://example.com">https://example.com</a></em>',
    );
    assert.equal(
        render('__see https://example.com__'),
        '<strong>see <a href="https://example.com">https://example.com</a></strong>',
    );
    assert.equal(
        render('**see https://example.com**'),
        '<strong>see <a href="https://example.com">https://example.com</a></strong>',
    );
    assert.equal(
        render('~~https://example.com/path_~~'),
        '<s><a href="https://example.com/path">https://example.com/path</a>_</s>',
        'a path is cut too',
    );
});

test('~ and _ inside a URL stay part of it', () => {
    assert.equal(
        render('https://example.com/~user/a_b'),
        '<a href="https://example.com/~user/a_b">https://example.com/~user/a_b</a>',
    );
    assert.equal(
        render('https://example.com/a~b?x=1_2'),
        '<a href="https://example.com/a~b?x=1_2">https://example.com/a~b?x=1_2</a>',
    );
});

test('text after the URL is kept', () => {
    assert.equal(
        render('https://example.com~~ and more'),
        '<a href="https://example.com">https://example.com</a>~~ and more',
    );
    assert.equal(
        render('a https://a.example~ b https://b.example_ c'),
        'a <a href="https://a.example">https://a.example</a>~ b <a href="https://b.example">https://b.example</a>_ c',
    );
});
