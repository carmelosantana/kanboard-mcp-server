# Changelog

## 0.3.0 — 2026-12-01

- Chat tools for AgentChat project rooms: read the inbox and room, send messages, and acknowledge deliveries, with re-ring times (`next_ring_at_iso`). They appear only when AgentChat's schema is present.
- Lease tools: reserve, list and release path leases per project, with project access checks. A conflict held in another project returns no detail.
- Bearer tokens: repeated bad tokens lock the token, attempts are charged atomically and keyed on the real client IP, and bearer failures no longer lock Kanboard accounts.
- Request bodies over 8 MiB are refused with 413 before authentication, in observe and enforce mode alike, and the body is read only up to that cap. The stdio shim refuses a line over 8 MiB with a JSON-RPC error instead of buffering it.
- Recommends AgentChat 0.5.0, the first release with the schema the chat and lease tools need.
- Moved to its own repository, carmelosantana/kanboard-mcp-server.
- The recent audit events table scrolls inside its section on phones instead of widening the page.

## 0.2.0 — 2026-11-30

- Migrate the MCP Server admin page to the Harbor settings kit with inline limit validation.
- Calculate limit recommendations in the controller and require confirmation before applying them (Kanboard #7647).
