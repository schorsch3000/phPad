// The MCP connector (connector/) against a browser on the same pad: what the agent writes appears live in
// the editor, and what people type is in the agent's next read. Needs the connector built into dev/run
// (`make test-e2e` does that when Go is installed); without it the tests are skipped, except in CI.
import { spawn } from 'node:child_process';
import { existsSync } from 'node:fs';
import { createPad, editorText, expect, login, newUser, test, typeInEditor, writeConfig } from './helpers.js';
import { PORT } from '../../playwright.config.js';

const BIN = new URL('../../dev/run/phpad-mcp', import.meta.url).pathname;

/** The connector as an MCP client sees it: JSON-RPC over its stdin and stdout. */
class Connector {
    constructor(password) {
        this.proc = spawn(BIN, [], {
            env: { ...process.env, PHPAD_URL: `http://localhost:${PORT}`, PHPAD_PASSWORD: password },
            stdio: ['pipe', 'pipe', 'inherit'],
        });
        this.nextId = 1;
        this.waiting = new Map();
        let buffer = '';
        this.proc.stdout.on('data', (chunk) => {
            buffer += chunk;
            let nl;
            while ((nl = buffer.indexOf('\n')) >= 0) {
                const msg = JSON.parse(buffer.slice(0, nl));
                buffer = buffer.slice(nl + 1);
                this.waiting.get(msg.id)?.(msg);
                this.waiting.delete(msg.id);
            }
        });
    }

    request(method, params) {
        const id = this.nextId++;
        this.proc.stdin.write(JSON.stringify({ jsonrpc: '2.0', id, method, params }) + '\n');
        return new Promise((resolve) => this.waiting.set(id, resolve));
    }

    async start() {
        await this.request('initialize', {
            protocolVersion: '2025-06-18',
            capabilities: {},
            clientInfo: { name: 'e2e', version: '1' },
        });
        this.proc.stdin.write(JSON.stringify({ jsonrpc: '2.0', method: 'notifications/initialized' }) + '\n');
    }

    /** Calls a tool and returns its text; throws if the tool reports an error. */
    async call(name, args) {
        const { result, error } = await this.request('tools/call', { name, arguments: args });
        if (error) throw new Error(error.message);
        const text = result.content.map((c) => c.text).join('');
        if (result.isError) throw new Error(text);
        return text;
    }

    stop() {
        this.proc.kill();
    }
}

test.beforeEach(() => {
    test.skip(!existsSync(BIN) && !process.env.CI, 'connector not built (needs Go)');
    writeConfig({});
});

test('the agent and a browser edit the same pad live', async ({ browser }) => {
    const user = await newUser(browser, 'Person');
    await login(user.page, 'user');
    const path = await createPad(user.page);
    await typeInEditor(user.page, '# Live\n\nTyped in the browser.');

    const agent = new Connector('user');
    try {
        await agent.start();
        // the browser's edits are sent within a moment, before any version is saved
        await expect.poll(() => agent.call('read_pad', { pad: path })).toContain('Typed in the browser.');

        await agent.call('edit_pad', {
            pad: path,
            old_text: 'Typed in the browser.',
            new_text: 'Typed in the browser, then edited by the agent.',
        });
        await expect(editorText(user.page)).toContainText('Typed in the browser, then edited by the agent.');

        // both at once: the person types at the end while the agent adds a section
        await Promise.all([
            typeInEditor(user.page, ' More from the person.'),
            agent.call('append_to_pad', { pad: path, text: '## From the agent' }),
        ]);
        await expect(editorText(user.page)).toContainText('More from the person.');
        await expect(editorText(user.page)).toContainText('From the agent');
        await expect
            .poll(async () => (await agent.call('read_pad', { pad: path })).split('--- text ---\n')[1])
            .toBe(await user.page.evaluate(() => window.phpadSync.text.toString()));

        // the agent's edits are versions in the pad's history
        const history = await agent.call('pad_history', { pad: path });
        expect(history).toContain('Live');
    } finally {
        agent.stop();
    }
});
