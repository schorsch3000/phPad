// Small wrapper around fetch for the phPad JSON API.

import { noteStyle } from './sitestyle.js';
import { noteVersion } from './version.js';

/** Random per tab, so the tab can recognise its own messages coming back from nchan. */
export const clientId = Math.random().toString(36).slice(2, 12);

let csrf = null;

export class ApiError extends Error {
    constructor(status, message) {
        super(message);
        this.status = status;
    }
}

export function setCsrf(token) {
    csrf = token;
}

/**
 * @param {string} path
 * @param {{method?: string, json?: unknown, body?: BodyInit, headers?: Record<string, string>, keepalive?: boolean}} [options]
 *   keepalive: the request survives the page being closed (unlike sendBeacon it can carry headers)
 */
export async function api(path, { method = 'GET', json, body, headers = {}, keepalive = false } = {}) {
    const h = { 'X-Client-Id': clientId, ...headers };
    if (csrf) h['X-CSRF-Token'] = csrf;
    if (json !== undefined) {
        h['Content-Type'] = 'application/json';
        body = JSON.stringify(json);
    }
    const res = await fetch(path, {
        method,
        headers: h,
        body,
        keepalive,
        cache: 'no-store',
        credentials: 'same-origin',
    });
    noteVersion(res.headers.get('X-Phpad-Version'));
    noteStyle(res.headers.get('X-Phpad-Style'));
    const data = await res.json().catch(() => ({}));
    if (!res.ok) {
        // nginx answers an oversized request itself (HTML, no JSON error), before PHP sees it
        const fallback =
            res.status === 413 ? 'Too large for the server (nginx client_max_body_size)' : `HTTP ${res.status}`;
        throw new ApiError(res.status, data.error || fallback);
    }
    return data;
}

/** Current role, access level and CSRF token. */
export async function loadMe() {
    const me = await api('/api/me');
    setCsrf(me.csrf);
    return me;
}

export function toBase64(bytes) {
    let s = '';
    for (let i = 0; i < bytes.length; i += 0x8000) s += String.fromCharCode(...bytes.subarray(i, i + 0x8000));
    return btoa(s);
}

export function fromBase64(b64) {
    const s = atob(b64);
    const bytes = new Uint8Array(s.length);
    for (let i = 0; i < s.length; i++) bytes[i] = s.charCodeAt(i);
    return bytes;
}
