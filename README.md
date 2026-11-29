# phPad

**Write Markdown together, live, on a server you already have.** phPad is a self-hosted collaborative Markdown editor: several people type in the same pad at once, see each other's cursors, and get a live preview, a version history and slides from the same text. It is plain PHP with SQLite behind nginx with the nchan module, with no Node.js or database server to run, and it comes as one small Docker container.

![Two people editing a pad: Markdown on the left, live preview on the right, the other person's cursor in the table](docs/images/editor.png)

## What it is good at

- **Real-time editing without conflicts.** Yjs merges everyone's typing in the browser; remote text appears as it was typed, with named cursors.
- **Markdown with the extras teams use:** tables, clickable checkboxes, `[TOC]`, highlighted code with line numbers and a copy button, footnotes, info boxes, emoji. A built-in guide shows all of it.
- **History:** versions are saved as people pause; any version can be restored, and the restore can be undone.
- **Presentations from the same pad:** `---` separates slides, the audience follows the presenter's link.
- **Small:** about 40 MB of memory, no Node.js or database server at runtime, no background processes. On a Raspberry Pi 3 it serves 60 people typing at once and delivers 99 % of their edits within 50 ms of sending, with a tenth of the memory HedgeDoc or Docmost need ([benchmark](docs/benchmark.md)).
- **Simple access control:** one setting for the whole server (public, public-read or private), shared passwords for users and admins, no accounts to manage.

![A slide in presentation mode](docs/images/presentation.png)

## Quick start (Docker)

```bash
mkdir phpad && cd phpad
curl -O https://raw.githubusercontent.com/schorsch3000/phpad/main/docker-compose.yml
echo 'PHPAD_ADMIN_PASSWORD=choose-a-long-password' > .env
docker compose up -d
```

Open http://localhost:8080 and log in with that password. The image runs on amd64 and arm64. For HTTPS, put a reverse proxy in front; see [Docker](docs/docker.md).

Installing on a web server with PHP-FPM and nginx instead: [Installation](docs/installation.md).

## Documentation

Everything else is in [`docs/`](docs/README.md): installation, configuration, operation, the Markdown features, how phPad works inside, and how to develop it.

## License

MIT, see [LICENSE](LICENSE).
