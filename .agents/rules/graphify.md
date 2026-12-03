---
trigger: always_on
description: Consult the graphify knowledge graph at graphify-out/ for codebase and architecture questions.
---

## graphify

This project has a graphify knowledge graph at graphify-out/.

Rules:
- **When to use:** Only for unfamiliar multi-module architecture, blast-radius checks, or tracing cross-module dependencies when `graphify-out/graph.json` exists.
- **When to skip:** Do NOT run Graphify when the target file, route, or symbol is already known (e.g., from a screenshot, error, or direct `grep`/`rg`), or for Tier 1 single-file/UI/copy fixes. Never run `graphify` and `grep` redundantly on the same turn for a known target.
- **Keep queries tight:** Query specific symbol or file names with `graphify path "<A>" "<B>"`, `graphify explain "<concept>"` / `get_node`, or `graphify query "<ExactSymbol>"` rather than broad phrases (e.g., `"group card"`) that trigger 100+ node BFS explosions and truncate under the 2,000-token budget.
- **MCP fallback:** If MCP `query_graph` errors on unexpanded `${workspace.path}`, use the CLI (`graphify query` / `graphify path` / `graphify explain`) directly instead of retrying MCP.
- If `graphify-out/wiki/index.md` exists, navigate it for broad module context instead of reading raw files.
- Read `graphify-out/GRAPH_REPORT.md` only for broad architecture review or when `query`/`path`/`explain` do not surface enough context.
- After modifying code files in this session, run `graphify update .` to keep the local graph current (AST-only, no API cost).
