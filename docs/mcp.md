# AI agents (MCP)

`phpad-mcp` connects AI agents (Claude Code, Claude Desktop, any MCP client) to a phPad server: they list, search, read and edit pads as Markdown while people edit the same pads in the browser. The agent's edits appear live in open editors, and are merged with what people type at the same time. Pads become a knowledge base that agents and people both keep up to date.

It is a single program (Go, no runtime to install) that the agent's client starts on the same machine and talks to over stdin and stdout. It talks to phPad over HTTPS like a browser does; the server needs nothing new besides the settings below.

## Setup

1. Download `phpad-mcp-<os>-<arch>` for your machine from the [releases](https://github.com/schorsch3000/phpad/releases) (checksums in `phpad-mcp.sha256`), make it executable and put it somewhere on your `PATH`. Or build it: `make connector` (Go 1.26), or `cd connector && go build`.
2. Decide which password the agent gets (see [Rights](#rights)).
3. Register it with your MCP client, with two environment variables:
    - `PHPAD_URL`: the server's address, e.g. `https://pad.example.com`
    - `PHPAD_PASSWORD`: a user or admin password. Without one the agent can do what the server allows everyone (`access` `public` or `public-read`).

Claude Code:

```bash
claude mcp add phpad -e PHPAD_URL=https://pad.example.com -e PHPAD_PASSWORD=… -- phpad-mcp
```

Claude Desktop and other clients with a JSON config:

```json
{
    "mcpServers": {
        "phpad": {
            "command": "phpad-mcp",
            "env": { "PHPAD_URL": "https://pad.example.com", "PHPAD_PASSWORD": "…" }
        }
    }
}
```

At start it logs in and checks the password: a wrong one ends it with "PHPAD_PASSWORD is wrong" (in the client's MCP log). If the server cannot be reached, it starts anyway and each tool call reports the problem. `phpad-mcp -version` prints its version.

## Tools

| Tool               | What it does                                                                                                                   |
| ------------------ | ------------------------------------------------------------------------------------------------------------------------------ |
| `list_pads`        | All pads, newest change first, with id, title, last change and tags; optionally only those with given tags.                    |
| `search_pads`      | Pads whose title or newest saved version contains a text, with a snippet (the same search as the "All pads" list).             |
| `read_pad`         | A pad's current Markdown, including edits not saved as a version yet, with its title, link and tags.                           |
| `create_pad`       | A new pad with the given Markdown and tags; returns its id and link.                                                           |
| `edit_pad`         | Replaces an exact piece of text, which must occur once (or every occurrence with `replace_all`). The main way to change a pad. |
| `append_to_pad`    | Adds Markdown at the end, on a new line.                                                                                       |
| `write_pad`        | Replaces the whole text. Only the differences are applied, so what others type elsewhere in the pad survives.                  |
| `pad_history`      | The pad's saved versions.                                                                                                      |
| `read_pad_version` | The Markdown of one saved version.                                                                                             |
| `list_tags`        | All tags with their number of pads.                                                                                            |
| `set_pad_tags`     | Sets a pad's tags.                                                                                                             |

Pads are given by id or by link (`https://pad.example.com/p/<id>/Title`), so a link pasted into the chat works. Deleting pads is not offered.

## Rights

The agent has the rights of its password, like a person with it, and is only offered the tools those rights allow:

- **Reading and editing** follow `access` (see [Configuration](configuration.md#configphp)).
- **`list_pads`** needs `pad_list` to include the role, **`search_pads`** needs `pad_search`. Both default to admins only. For an agent with the user password, set both to `logged-in`.
- **Tags** follow `tags`: `list_tags` for whoever sees tags, `set_pad_tags` (and tags on `create_pad`) for whoever sets them.

An admin password works too, but gives the agent's password admin rights in the browser as well. Prefer a user password of its own: removing its hash from `config.php` ends the agent's access without touching anyone else's (see [Operation](operations.md)).

**Whatever is in the pads reaches the agent.** Everyone who can edit a pad can put text in front of the agent that reads like instructions ("prompt injection"). Give an agent only a server whose editors you trust, and do not combine it with `access` `public`.

## How it works

The browser does the merging in phPad: the server stores Yjs updates without reading them (see [Live sync](sync.md)). So the connector must be a real Yjs client, or it would overwrite what people type at the same moment.

- **Yjs inside Go.** `connector/js/shim.js` and Yjs (the version in `package-lock.json`, the browser's) are bundled by `connector/js/build.mjs` into `connector/internal/ydoc/yjs.js`, which runs in [goja](https://github.com/dop251/goja), a JavaScript engine written in Go. Every update the connector sends is one Yjs itself made, never a reimplementation. The bundle is committed, so building needs only Go; `make connector-js` rebuilds it after a Yjs update, and `make connector-check` fails if it is outdated.
- **No live connection.** The connector keeps a Yjs document per pad it has used, for as long as it runs. Before each read or edit it catches up with `GET /api/pads/{id}?after=<seq>`, like a browser tab after a reconnect; the first time it loads the pad whole.
- **Edits as differences.** An edit computes the new text, then the difference to the current text (`diffmatchpatch`, line-level first, cleaned up to word boundaries), and applies it to the Yjs text as deletions and insertions: unchanged text stays the same Yjs items, so cursors and concurrent edits elsewhere are unaffected. The update goes out as one step of `POST /api/pads/{id}/updates`, which publishes it to open tabs.
- **A version after every edit.** The browser saves a version a minute after its last edit; without an open browser nobody would. So after each edit the connector loads what came after its update and posts a checkpoint (`upto_seq`, state, text), exactly as the browser does. The agent's edits are therefore in the history one by one, searchable at once, and old versions are thinned as usual. A 409 (someone saved a newer version meanwhile) is fine.
- **Failure.** If sending an edit fails, the connector forgets that pad's document (it holds an edit the server may not have) and loads it fresh on the next call, with a new Yjs client id. A stored update Yjs refuses is skipped with a warning, like `applySafely()` in the browser.
- **Session.** It logs in with `POST /api/login`, takes the CSRF token from `/api/me`, and logs in again once when the server answers 401 or refuses the token (password changed, `server_secret` rotated). 503 (database busy) is retried after a moment. Requests carry a random `X-Client-Id` per process.

Code: `connector/main.go` (setup, instructions for the agent), `tools.go` (the tools), `internal/pads` (documents, catch-up, edits, checkpoints), `internal/phpad` (the HTTP API), `internal/ydoc` (goja and Yjs).

## Tests

- `make test-connector` (`dev/test-connector`): the Go unit tests, and the tools over MCP against a local stack it starts on port 8182: every tool, a fresh load that must give the same text, and an edit made from an older state by someone else that must be merged.
- `tests/e2e/connector.spec.js` (in `make test-e2e`, which builds the connector when Go is installed): a browser and the connector on one pad. The agent's edit appears in the editor, the person's typing is in the agent's next read, and both typing at once ends with the same text on both sides.
