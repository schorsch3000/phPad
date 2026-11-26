// Client-side navigation. main.js listens for the event and renders the matching view;
// keeping this separate stops the views from importing main.js (and with it the stylesheet).

export function navigate(path, { replace = false } = {}) {
    if (path !== location.pathname) {
        if (replace) history.replaceState(null, '', path);
        else history.pushState(null, '', path);
    }
    window.dispatchEvent(new Event('phpad:navigate'));
}
