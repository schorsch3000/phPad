# phpad-mcp

The MCP connector for phPad: AI agents list, search, read and edit pads while people edit them live in the browser. A Go program that runs the browser's Yjs inside goja.

Setup, tools, rights and how it works: [docs/mcp.md](../docs/mcp.md).

```bash
make connector       # from the repository root: dist/phpad-mcp-<os>-<arch> for every platform
make test-connector  # unit tests, and the tools against a local stack on :8182
```
