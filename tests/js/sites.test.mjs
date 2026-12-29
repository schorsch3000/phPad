// The list of other sites (frontend/src/sites.js): addresses, merging, and the fragment it travels in.
//   node --test tests/js/*.test.mjs   (make test-js)

import { test } from 'node:test';
import assert from 'node:assert/strict';
import { changes, decodeList, encodeList, mergeLists, parseOrigin } from '../../frontend/src/sites.js';

const site = (origin, at, extra = {}) => ({ origin, label: '', at, removed: false, ...extra });

test('a typed address becomes an origin, https unless given', () => {
    assert.equal(parseOrigin('pad.example.org'), 'https://pad.example.org');
    assert.equal(parseOrigin(' Pad.Example.org/p/abc?x#y '), 'https://pad.example.org');
    assert.equal(parseOrigin('http://localhost:8181/'), 'http://localhost:8181');
    assert.equal(parseOrigin('https://pad.example.org:8443'), 'https://pad.example.org:8443');
    for (const bad of [
        '',
        '   ',
        'javascript:alert(1)',
        'ftp://pad.example.org',
        'https://user:pw@pad.example.org',
        'a b',
    ])
        assert.equal(parseOrigin(bad), null, bad);
});

test('merging keeps the newer entry per site, removals included', () => {
    const a = { key: 'aaaaaaaa', sites: [site('https://a.org', 1), site('https://b.org', 5, { label: 'B' })] };
    const b = {
        key: 'bbbbbbbb',
        sites: [site('https://b.org', 3, { label: 'old' }), site('https://a.org', 2, { removed: true })],
    };
    const merged = mergeLists(a, b);
    assert.equal(merged.key, 'bbbbbbbb'); // the larger key, the same on both sides
    assert.deepEqual(mergeLists(b, a), merged);
    assert.deepEqual(
        merged.sites.map((s) => [s.origin, s.label, s.removed]),
        [
            ['https://b.org', 'B', false],
            ['https://a.org', '', true],
        ],
    );
    // a site added again after its removal is back
    assert.equal(
        mergeLists(merged, { sites: [site('https://a.org', 9)] }).sites.find((s) => s.origin === 'https://a.org')
            .removed,
        false,
    );
});

test('only changes to what is shown count', () => {
    const list = { key: 'aaaaaaaa', sites: [site('https://a.org', 5), site('https://c.org', 5, { removed: true })] };
    assert.equal(changes(list, { sites: [site('https://a.org', 1)] }), false);
    assert.equal(changes(list, { sites: [site('https://c.org', 1)] }), false); // older than its removal
    assert.equal(changes(list, { sites: [site('https://b.org', 1)] }), true);
    assert.equal(changes(list, { sites: [site('https://a.org', 6, { label: 'A' })] }), true);
    assert.equal(changes(list, { sites: [site('https://a.org', 6, { removed: true })] }), true);
});

test('the fragment carries the list, not readable at a glance', async () => {
    const list = {
        key: 'k3y-for_test',
        sites: [
            site('https://notes.example.org', 1735000000000, { label: 'Team notes' }),
            site('https://x.org', 2, { removed: true }),
        ],
    };
    const text = await encodeList(list);
    assert.match(text, /^[A-Za-z0-9_-]+$/);
    assert.doesNotMatch(text, /example|notes|Team/);
    assert.deepEqual(await decodeList(text), mergeLists(list, {}));
});

test('a broken or foreign fragment is no list, and bad entries are dropped', async () => {
    assert.equal(await decodeList('not-a-list'), null);
    assert.equal(await decodeList(''), null);
    const text = await encodeList({
        key: 'x',
        sites: [site('javascript:alert(1)', 1), site('https://ok.org', 1), { origin: 'https://ok2.org', at: 'soon' }],
    });
    const list = await decodeList(text);
    assert.equal(list.key, ''); // too short to be one
    assert.deepEqual(
        list.sites.map((s) => s.origin),
        ['https://ok.org'],
    );
});
