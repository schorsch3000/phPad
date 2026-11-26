// "Join pad" dialog: display name always, password when this server needs one for what the user wants.

import { api, loadMe } from '../api.js';
import { h, modal } from '../dom.js';
import { getColor, getName, setName } from '../local.js';

/**
 * Resolves with the (possibly updated) "me" once the user has joined, read-only or with a login.
 * @param {object} me result of /api/me
 * @param {{askName?: boolean, forcePassword?: boolean}} options
 */
export function joinDialog(me, { askName = true, forcePassword = false } = {}) {
    return new Promise((resolve) => {
        const needsPassword = me.role === 'anon' && (forcePassword || me.access !== 'public');
        const { color } = getColor();

        const nameInput = h('input', {
            id: 'join-name',
            type: 'text',
            value: getName(),
            maxlength: 40,
            autocomplete: 'nickname',
            required: true,
        });
        const passwordInput = h('input', { id: 'join-password', type: 'password', autocomplete: 'current-password' });
        const error = h('p', { class: 'form-error', role: 'alert' });

        const passwordHint = !me.can_read
            ? 'This server is private. The password is needed to read and edit.'
            : 'Needed to edit on this server. You stay logged in on this device.';

        const form = h(
            'form',
            { class: 'card join', 'aria-labelledby': 'join-title' },
            h(
                'div',
                { class: 'stack-6' },
                h('h1', { id: 'join-title' }, askName ? 'Join pad' : 'Log in'),
                askName && h('p', { class: 'muted' }, 'Others see your name next to your cursor.'),
            ),
            askName &&
                h(
                    'div',
                    { class: 'field' },
                    h('label', { for: 'join-name' }, 'Your name'),
                    h(
                        'div',
                        { class: 'row-8' },
                        nameInput,
                        h('span', {
                            class: 'swatch',
                            style: `background:${color}`,
                            role: 'img',
                            'aria-label': 'Your cursor color',
                            title: 'Your cursor color',
                        }),
                    ),
                ),
            needsPassword &&
                h(
                    'div',
                    { class: `field${askName ? ' separated' : ''}` },
                    h('label', { for: 'join-password' }, 'Password'),
                    passwordInput,
                    h('span', { class: 'hint' }, passwordHint),
                ),
            error,
            h(
                'div',
                { class: 'actions' },
                needsPassword &&
                    me.can_read &&
                    h('button', { type: 'button', class: 'btn', onclick: () => finish(false) }, 'Read only'),
                h('button', { type: 'submit', class: 'btn primary' }, needsPassword && !askName ? 'Log in' : 'Join'),
            ),
        );

        const overlay = h('div', { class: 'overlay' }, form);
        document.body.append(overlay);
        (askName && !nameInput.value ? nameInput : needsPassword ? passwordInput : nameInput).focus();

        async function finish(withPassword) {
            if (askName) {
                const name = nameInput.value.trim().slice(0, 40);
                if (!name) {
                    error.textContent = 'Please enter a name.';
                    nameInput.focus();
                    return;
                }
                setName(name);
            }
            let current = me;
            if (withPassword && needsPassword && passwordInput.value !== '') {
                try {
                    await api('/api/login', { method: 'POST', json: { password: passwordInput.value } });
                    current = await loadMe();
                } catch (err) {
                    error.textContent =
                        err.status === 429 ? 'Too many attempts. Wait a few minutes.' : 'Wrong password.';
                    passwordInput.select();
                    return;
                }
            } else if (withPassword && needsPassword && !me.can_read) {
                error.textContent = 'This server needs a password.';
                passwordInput.focus();
                return;
            }
            overlay.remove();
            resolve(current);
        }

        form.addEventListener('submit', (e) => {
            e.preventDefault();
            finish(true);
        });
    });
}

/** Lets the user change their display name later. Resolves with the new name, or null if cancelled. */
export function nameDialog() {
    return new Promise((resolve) => {
        const input = h('input', {
            id: 'rename',
            type: 'text',
            value: getName(),
            maxlength: 40,
            autocomplete: 'nickname',
            required: true,
        });
        const form = h(
            'form',
            { class: 'modal-body stack-12' },
            h('div', { class: 'field' }, h('label', { for: 'rename' }, 'Your name'), input),
            h(
                'div',
                { class: 'actions' },
                h('button', { type: 'button', class: 'btn', onclick: () => dialog.close() }, 'Cancel'),
                h('button', { type: 'submit', class: 'btn primary' }, 'Save'),
            ),
        );
        const dialog = modal('Change your name', form);
        let saved = null;
        form.addEventListener('submit', (e) => {
            e.preventDefault();
            const name = input.value.trim().slice(0, 40);
            if (!name) return input.focus();
            setName(name);
            saved = name;
            dialog.close();
        });
        dialog.addEventListener('close', () => resolve(saved));
        input.select();
    });
}
