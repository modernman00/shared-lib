---
name: portfolio-ops-audit
description: Cross-app health, shared-lib version drift, PHP syntax, and single-flight gate audit workflow using the Portfolio Control MCP App across all 8 ModernMan apps.
---

# Portfolio Ops & Drift Audit

Use this workflow when auditing the health of `shared-lib`, `shared-js-lib`, and the 8 portfolio applications (`PartyPlatform`, `FamilyPlatform`, `iDecide`, `iAccount`, `TenantScore`, `ExecMind`, `LoanEasyFinance`, `BCP`).

## 1. Open or Scan with Portfolio Control

- Call `open_portfolio_dashboard` (or open **Portfolio Control** from the side-pane `+` menu or left sidebar) to view live git status, `shared-lib` drift, gate script presence, and single-flight lock state across all 10 repositories.
- Use `scan_portfolio_status` for headless JSON refreshes, `inspect_app_details` to inspect recent commits and modified files on a specific repo, and `lint_app_php` to run `php -l` across modified PHP files.

## 2. Single-Flight Gate Execution (Invariant #13)

Before running `bash scripts/autonomous_gate.sh` or `bash scripts/preflight.sh` in any app:

1. Check the **Single-Flight Guard** indicator in Portfolio Control (or run `pgrep -fl "autonomous_gate|preflight\.sh|playwright|chrome-headless-shell"`).
2. Never run multiple gate or Playwright processes concurrently on an 8 GB host.
3. Run `bash scripts/autonomous_gate.sh` during iteration and `bash scripts/preflight.sh` once prior to release.
