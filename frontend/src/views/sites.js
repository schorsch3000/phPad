// "Other sites" at /sites: the user's own list of phPad sites to switch to from the start page. Only this
// browser knows it; see sites.js for how it travels from site to site without any server seeing it.

import { h, icon, modal, toast } from '../dom.js';
import { navigate } from '../router.js';
import { addSite, otherSites, parseOrigin, removeSite, siteName, switchTo } from '../sites.js';

export function sitesView(root) {
    const list = h('ul', { class: 'recent sites' });
    const address = h('input', {
        id: 'site-address',
        type: 'text',
        placeholder: 'pad.example.org',
        autocomplete: 'off',
        spellcheck: 'false',
        required: true,
    });
    const label = h('input', { id: 'site-label', type: 'text', maxlength: 60, placeholder: 'Team notes' });
    const error = h('p', { class: 'form-error', role: 'alert' });

    function renderList() {
        const sites = otherSites();
        list.replaceChildren(
            ...sites.map((site) =>
                h(
                    'li',
                    {},
                    h(
                        'a',
                        {
                            href: site.origin,
                            rel: 'noreferrer',
                            onclick: (e) => {
                                e.preventDefault();
                                switchTo(site.origin);
                            },
                        },
                        h('span', { class: 'recent-title' }, siteName(site)),
                        site.label && h('span', { class: 'recent-time' }, site.origin.replace(/^https:\/\//, '')),
                    ),
                    h(
                        'button',
                        {
                            class: 'icon-btn ghost',
                            'aria-label': `Remove ${siteName(site)}`,
                            title: 'Remove from the list',
                            onclick: () => {
                                removeSite(site.origin);
                                renderList();
                            },
                        },
                        icon('close', 14),
                    ),
                ),
            ),
        );
        if (sites.length === 0) list.append(h('li', { class: 'muted empty' }, 'No other sites yet.'));
    }

    const form = h(
        'form',
        { class: 'stack-12 sites-form' },
        h('h2', {}, 'Add a site'),
        h(
            'div',
            { class: 'field' },
            h('label', { for: 'site-address' }, 'Address'),
            address,
            h('span', { class: 'hint' }, 'The address of another phPad, e.g. pad.example.org.'),
        ),
        h('div', { class: 'field' }, h('label', { for: 'site-label' }, 'Name (optional)'), label),
        error,
        h('div', { class: 'actions' }, h('button', { type: 'submit', class: 'btn primary' }, 'Add')),
    );
    form.addEventListener('submit', (e) => {
        e.preventDefault();
        const origin = parseOrigin(address.value);
        if (!origin) {
            error.textContent = 'That is not an address.';
            return address.focus();
        }
        if (origin === location.origin) {
            error.textContent = 'That is this site.';
            return address.focus();
        }
        addSite(origin, label.value.trim().slice(0, 60));
        error.textContent = '';
        address.value = '';
        label.value = '';
        renderList();
        address.focus();
    });

    root.append(
        h(
            'div',
            { class: 'home' },
            h(
                'header',
                { class: 'home-head' },
                h(
                    'a',
                    {
                        class: 'brand',
                        href: '/',
                        onclick: (e) => {
                            e.preventDefault();
                            navigate('/');
                        },
                    },
                    h('span', { class: 'brand-ph' }, 'ph'),
                    'Pad',
                ),
            ),
            h(
                'main',
                { class: 'home-main' },
                h('h1', { class: 'pads-heading' }, 'Other sites'),
                h(
                    'p',
                    { class: 'muted' },
                    'Other phPad sites to switch to from the start page. Only this browser knows the list, no server sees it. When you switch, it goes along to the other site, so the list is the same there.',
                ),
                list,
                form,
            ),
        ),
    );
    document.title = 'Other sites';
    renderList();
    const refresh = () => renderList();
    window.addEventListener('phpad:sites', refresh);
    return () => window.removeEventListener('phpad:sites', refresh);
}

/** Asks whether to take the list of sites a link brought. Resolves true to take it. */
export function confirmSites(sites, added) {
    return new Promise((resolve) => {
        let answer = false;
        const dialog = modal(
            'Take this list of sites?',
            h(
                'div',
                { class: 'modal-body stack-12' },
                h(
                    'p',
                    {},
                    'The link you followed brings a list of phPad sites to switch to. Take it only if you came here from one of your own sites.',
                ),
                h(
                    'ul',
                    { class: 'site-confirm' },
                    sites.length === 0 && h('li', { class: 'muted' }, 'No other sites.'),
                    sites.map((site) =>
                        h(
                            'li',
                            {},
                            siteName(site),
                            site.label && h('span', { class: 'muted' }, ` ${site.origin}`),
                            added.has(site.origin) && h('span', { class: 'site-new' }, ' new'),
                        ),
                    ),
                ),
                h(
                    'div',
                    { class: 'actions' },
                    h('button', { type: 'button', class: 'btn', onclick: () => dialog.close() }, 'Ignore'),
                    h(
                        'button',
                        {
                            type: 'button',
                            class: 'btn primary',
                            onclick: () => {
                                answer = true;
                                dialog.close();
                            },
                        },
                        'Take the list',
                    ),
                ),
            ),
        );
        dialog.addEventListener('close', () => {
            if (answer) toast('List of sites taken.');
            resolve(answer);
        });
    });
}
