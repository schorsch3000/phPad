// self-hosted fonts (bundled, no requests to font services): Fira Sans for the UI, Fira Code for code
import '@fontsource/fira-sans/400.css';
import '@fontsource/fira-sans/400-italic.css';
import '@fontsource/fira-sans/500.css';
import '@fontsource/fira-sans/600.css';
import '@fontsource/fira-sans/700.css';
import '@fontsource-variable/fira-code/wght.css';
import './style.css';
import { loadMe } from './api.js';
import { applyCodeTheme, applyColorMode } from './theme.js';
import { watchVersion } from './version.js';
import { initSiteStyle } from './sitestyle.js';
import { h, toast } from './dom.js';
import { homeView } from './views/home.js';
import { joinDialog } from './views/join.js';
import { confirmSites, sitesView } from './views/sites.js';
import { importFromLink } from './sites.js';
import { routePath } from './titlehash.js';

applyColorMode(); // first thing: a chosen light or dark mode should not flash in the other one
// a list of sites that came with the link (switching from another site) leaves the address bar at once
importFromLink(confirmSites);

const app = document.getElementById('app');

// The editor views are separate chunks. A tab still running an older build may ask for a chunk
// that a deploy removed: then reload once to get the current build.
async function load(importer) {
    try {
        return await importer();
    } catch (err) {
        if (!sessionStorage.getItem('phpad.reloaded')) {
            sessionStorage.setItem('phpad.reloaded', '1');
            location.reload();
        }
        throw err;
    }
}
const loadPad = () => load(() => import('./views/pad.js'));
const loadPresent = () => load(() => import('./views/present.js'));
const loadHelp = () => load(() => import('./views/help.js'));
const loadStyle = () => load(() => import('./views/style.js'));
const loadPads = () => load(() => import('./views/pads.js'));

/** Each view returns a cleanup function that is called before the next view renders. */
let cleanup = () => {};

let renderedPath = null;
let firstRender = true;

async function render() {
    renderedPath = routePath(location.pathname);
    cleanup();
    cleanup = () => {};
    app.replaceChildren();

    let me;
    try {
        me = await loadMe();
        applyCodeTheme(me.code_theme);
        if (firstRender) initSiteStyle(me.style);
        firstRender = false;
    } catch {
        app.append(
            h('main', { class: 'center-page' }, h('p', {}, 'phPad could not reach the server. Reload to try again.')),
        );
        return;
    }

    const path = location.pathname;
    let m;
    // both may end in the title (/p/<id>/Team-meeting), which only makes links readable
    if ((m = path.match(/^\/p\/([A-Za-z0-9_-]{22})\/present\/([A-Za-z0-9_-]{22})(?:\/[^/]*)?$/))) {
        if (!me.can_read) me = await joinDialog(me, { askName: false });
        cleanup = me.can_read ? (await loadPresent()).presentView(app, me, m[1], m[2]) : homeView(app, me);
    } else if (path === '/pads') {
        if (me.role === 'anon' && !me.can_list) me = await joinDialog(me, { askName: false, forcePassword: true });
        if (me.can_list) cleanup = (await loadPads()).padsView(app, me);
        else {
            toast('You cannot see the list of all pads.');
            cleanup = homeView(app, me);
        }
    } else if (path === '/sites') {
        if (!me.can_read) me = await joinDialog(me, { askName: false });
        cleanup = me.can_read ? sitesView(app) : homeView(app, me);
    } else if (path === '/help') {
        cleanup = (await loadHelp()).helpView(app);
    } else if (path === '/admin/style') {
        if (me.role === 'anon') me = await joinDialog(me, { askName: false, forcePassword: true });
        if (me.role === 'admin') cleanup = (await loadStyle()).styleView(app, me);
        else {
            toast('Only admins can change the site style.');
            cleanup = homeView(app, me);
        }
    } else if ((m = path.match(/^\/p\/([A-Za-z0-9_-]{22})(?:\/[^/]*)?$/))) {
        cleanup = (await loadPad()).padView(app, me, m[1]);
    } else {
        cleanup = homeView(app, me);
        // fetch the editor in the background, so opening a pad is instant
        (window.requestIdleCallback || setTimeout)(() => loadPad().catch(() => {}));
    }
    try {
        sessionStorage.removeItem('phpad.reloaded');
    } catch {
        // storage unavailable
    }
}

// in-page jumps (footnotes, #anchors) also fire popstate; only a new path needs a new view (the title
// part of a path does not count: it changes while people type)
window.addEventListener('popstate', () => {
    if (routePath(location.pathname) !== renderedPath) render();
});
window.addEventListener('phpad:navigate', render);
watchVersion();
render();
