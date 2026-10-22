# Progress — Semplice Bridge (Semplice_Mcp)

> Repo: AmazeInteractive/Semplice_Mcp · Local: ~/workspace/semplice-bridge/
> Target site: amazeinteractive.com (WordPress + Semplice 6)
> Last updated: October 22, 2026

## Timeline
- **Oct 11, 2026** — Built v1.1.0 while debugging a stale Leadmarket preview: token-authenticated REST API to probe, read, and write Semplice page-builder content directly — no wp-admin editor session needed.
- **Oct 22** — semplice-bridge.php pushed to GitHub (commit 2c29fa3). Progress.md + Memory.md added. (The .zip distribution can't go through the GitHub connector — it stays in the local workspace.)

## Endpoints
- GET  /wp-json/semplice-bridge/v1/probe/<post_id> — post meta keys + sizes
- GET  /wp-json/semplice-bridge/v1/content/<post_id> — read raw Semplice content
- POST /wp-json/semplice-bridge/v1/content/<post_id> — write (body: key + raw_b64); backs up first, byte-verifies after
- POST /wp-json/semplice-bridge/v1/restore/<post_id> — restore a backup
- GET  /wp-json/semplice-bridge/v1/diagnose/<post_id> — what the frontend actually sees
Auth: X-Bridge-Token header or ?token= (token stored in WP option, regenerable in Settings).

## Status
BUILT + in use for amazeinteractive.com Semplice edits.
