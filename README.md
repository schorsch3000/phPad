# phPad

**Write Markdown together, live, on your own server.** Several people type in one pad at once and see each other's cursors, a live preview, the version history and slides, all from the same text. PHP and SQLite behind nginx with nchan: no Node.js and no database server to run, one small Docker container.

![Two people editing a pad: Markdown on the left, live preview on the right, the other person's cursor in the table](docs/images/editor.png)

- **Live editing without conflicts:** Yjs merges everyone's typing; remote text appears as it was typed, with named cursors.
- **Markdown with the extras teams use:** tables, clickable checkboxes, `[TOC]`, highlighted code, math, diagrams and charts, info boxes, footnotes, and a built-in guide that shows all of it.
- **History:** versions are saved as people pause; compare any of them with the current text, restore it, undo the restore.
- **Slides from the same pad:** `---` starts a slide, the audience follows the presenter's link, the speaker view shows notes and the next slide.
- **Take it with you:** download as Markdown or as a self-contained web page, or print it.
- **Light:** about 40 MB of memory. A Raspberry Pi 3 serves 60 people typing at once, with a tenth of the memory HedgeDoc or Docmost need ([benchmark](docs/benchmark.md)).
- **Simple access:** public, public-read or private for the whole server, shared passwords for users and admins, no accounts.
- **AI agents as editors:** `phpad-mcp` lets agents (Claude Code, Claude Desktop, any MCP client) search, read and edit pads while people type in them, so pads can serve as a knowledge base for both ([AI agents](docs/mcp.md)).

![A slide in presentation mode](docs/images/presentation.png)

## Quick start

```bash
mkdir phpad && cd phpad
curl -O https://raw.githubusercontent.com/schorsch3000/phpad/main/docker-compose.yml
echo 'PHPAD_ADMIN_PASSWORD=choose-a-long-password' > .env
docker compose up -d
```

Open http://localhost:8080 and log in with that password. The image runs on amd64 and arm64; for HTTPS put a reverse proxy in front ([Docker](docs/docker.md)). Without Docker, on nginx and PHP-FPM: [Installation](docs/installation.md).

Everything else, from configuration to how it works inside: [`docs/`](docs/README.md).

## License

MIT, see [LICENSE](LICENSE).
