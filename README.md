# McpServer

Model Context Protocol server for Kanboard. This development skeleton registers the
bundled protocol core. Routes and tools are added in later tasks.

Requires Kanboard 1.2.49 or later and PHP 8.4 or later.

## Refresh the vendored core

Run from the kanboard-plugins checkout with a clean php-agents checkout:

```sh
./McpServer/scripts/sync-mcp-server.sh /path/to/php-agents
./testing/run-plugin-tests.sh McpServer
```

The sync copies the committed `src/Mcp/Server/` tree and regenerates the
autoload file and SHA-256 manifest. The manifest records the source commit.
Commit the regenerated files together.
