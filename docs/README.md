# phPad documentation

## Running phPad

- [Installation](installation.md): on a server with nginx, nchan and PHP-FPM
- [Docker](docker.md): the container, and what is inside it
- [Configuration](configuration.md): `config.php`, the command-line tools, environment variables
- [Operation](operations.md): passwords, pads, updates, backups, troubleshooting
- [Writing](writing.md): the Markdown features of a pad
- [AI agents (MCP)](mcp.md): `phpad-mcp`, so agents read and edit pads alongside people
- [Changelog](../CHANGELOG.md): what changed in each release, and what to do when updating

## How it works

- [Architecture](architecture.md): folders, request flow, endpoints
- [Features](features.md): pads, history, images, views, presentations
- [Live sync](sync.md): Yjs, nchan, catch-up, checkpoints, the load test
- [Auth and rate limits](auth.md)
- [Storage](storage.md): SQLite, the write buffer, the data model
- [Benchmark](benchmark.md): phPad, HedgeDoc and Docmost on a Raspberry Pi

## Working on it

- [Development](development.md): commands, local stack, conventions, tests, CI
